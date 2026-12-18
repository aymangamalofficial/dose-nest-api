<?php

declare(strict_types=1);

namespace DoseNest\Services;

use DoseNest\Exceptions\ApiException;
use DoseNest\Support\Time;
use DoseNest\Support\Validator;
use PDO;

/**
 * Manages assignments linking medications to physical boxes (1..3).
 *
 * Physical assumption: one box holds at most one active medication assignment
 * for any overlapping date range.
 */
final class AssignmentService
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listAssignments(?int $boxId = null, ?int $medicationId = null, ?bool $activeOnly = null): array
    {
        $where = [];
        $params = [];

        if ($boxId !== null) {
            $where[] = 'a.box_id = :box_id';
            $params[':box_id'] = $boxId;
        }
        if ($medicationId !== null) {
            $where[] = 'a.medication_id = :medication_id';
            $params[':medication_id'] = $medicationId;
        }
        if ($activeOnly !== null) {
            $where[] = 'a.is_active = :is_active';
            $params[':is_active'] = $activeOnly ? 1 : 0;
        }

        $sql = 'SELECT a.*, m.name AS medication_name, m.dosage AS medication_dosage, b.box_number
                FROM medication_assignments a
                INNER JOIN medications m ON m.id = a.medication_id
                INNER JOIN boxes b ON b.id = a.box_id';
        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' ORDER BY a.id DESC';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return array_map([$this, 'formatAssignment'], $stmt->fetchAll());
    }

    /**
     * @return array<string, mixed>
     */
    public function getAssignment(int $id): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT a.*, m.name AS medication_name, m.dosage AS medication_dosage, b.box_number
             FROM medication_assignments a
             INNER JOIN medications m ON m.id = a.medication_id
             INNER JOIN boxes b ON b.id = a.box_id
             WHERE a.id = :id'
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();

        if ($row === false) {
            throw ApiException::notFound("Assignment #{$id} not found.");
        }

        return $this->formatAssignment($row);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function createAssignment(array $input): array
    {
        $data = $this->validate($input);
        $this->assertForeignEntitiesExist($data['medication_id'], $data['box_id']);

        $this->pdo->beginTransaction();
        try {
            if ($data['is_active']) {
                $this->assertNoActiveBoxOverlap($data['box_id'], $data['start_date'], $data['end_date'], null);
            }

            $now = Time::nowUtcString();
            $stmt = $this->pdo->prepare(
                'INSERT INTO medication_assignments
                    (medication_id, box_id, quantity, start_date, end_date, is_active, created_at, updated_at)
                 VALUES
                    (:medication_id, :box_id, :quantity, :start_date, :end_date, :is_active, :created_at, :updated_at)'
            );
            $stmt->execute([
                ':medication_id' => $data['medication_id'],
                ':box_id' => $data['box_id'],
                ':quantity' => $data['quantity'],
                ':start_date' => $data['start_date'],
                ':end_date' => $data['end_date'],
                ':is_active' => $data['is_active'] ? 1 : 0,
                ':created_at' => $now,
                ':updated_at' => $now,
            ]);

            $id = (int) $this->pdo->lastInsertId();
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return $this->getAssignment($id);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function updateAssignment(int $id, array $input): array
    {
        $this->getAssignment($id);
        $data = $this->validate($input);
        $this->assertForeignEntitiesExist($data['medication_id'], $data['box_id']);

        $this->pdo->beginTransaction();
        try {
            if ($data['is_active']) {
                $this->assertNoActiveBoxOverlap($data['box_id'], $data['start_date'], $data['end_date'], $id);
            }

            $now = Time::nowUtcString();
            $stmt = $this->pdo->prepare(
                'UPDATE medication_assignments
                 SET medication_id = :medication_id,
                     box_id = :box_id,
                     quantity = :quantity,
                     start_date = :start_date,
                     end_date = :end_date,
                     is_active = :is_active,
                     updated_at = :updated_at
                 WHERE id = :id'
            );
            $stmt->execute([
                ':medication_id' => $data['medication_id'],
                ':box_id' => $data['box_id'],
                ':quantity' => $data['quantity'],
                ':start_date' => $data['start_date'],
                ':end_date' => $data['end_date'],
                ':is_active' => $data['is_active'] ? 1 : 0,
                ':updated_at' => $now,
                ':id' => $id,
            ]);

            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return $this->getAssignment($id);
    }

    public function deleteAssignment(int $id): void
    {
        $this->getAssignment($id);

        $this->pdo->beginTransaction();
        try {
            // Cancel un-sent pending commands tied to schedules of this assignment
            $cancelStmt = $this->pdo->prepare(
                "UPDATE device_commands
                 SET status = 'failed', error_message = 'Parent assignment was deleted'
                 WHERE status = 'pending'
                   AND schedule_id IN (SELECT id FROM medication_schedules WHERE assignment_id = :assignment_id)"
            );
            $cancelStmt->execute([':assignment_id' => $id]);

            $delStmt = $this->pdo->prepare('DELETE FROM medication_assignments WHERE id = :id');
            $delStmt->execute([':id' => $id]);

            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $input
     * @return array{medication_id: int, box_id: int, quantity: int, start_date: string, end_date: ?string, is_active: bool}
     */
    private function validate(array $input): array
    {
        $errors = [];

        $medicationId = Validator::requireInt($input, 'medication_id', $errors, 1);
        $boxId = Validator::requireInt($input, 'box_id', $errors, 1, 3);
        $quantity = array_key_exists('quantity', $input)
            ? Validator::requireInt($input, 'quantity', $errors, 0, 10000)
            : 1;
        $startDate = Validator::requireDate($input, 'start_date', $errors);

        $endDate = null;
        if (array_key_exists('end_date', $input) && $input['end_date'] !== null && $input['end_date'] !== '') {
            if (!is_string($input['end_date']) || !Validator::isValidDate(trim($input['end_date']))) {
                $errors['end_date'][] = 'end_date must be a valid date in YYYY-MM-DD format or null.';
            } else {
                $endDate = trim($input['end_date']);
            }
        }

        if ($startDate !== null && $endDate !== null && $endDate < $startDate) {
            $errors['end_date'][] = 'end_date must be on or after start_date.';
        }

        $isActive = Validator::optionalBool($input, 'is_active', $errors, true);
        Validator::assertNoErrors($errors);

        return [
            'medication_id' => (int) $medicationId,
            'box_id' => (int) $boxId,
            'quantity' => (int) $quantity,
            'start_date' => (string) $startDate,
            'end_date' => $endDate,
            'is_active' => $isActive,
        ];
    }

    private function assertForeignEntitiesExist(int $medicationId, int $boxId): void
    {
        $medStmt = $this->pdo->prepare('SELECT id FROM medications WHERE id = :id');
        $medStmt->execute([':id' => $medicationId]);
        if ($medStmt->fetch() === false) {
            throw ApiException::validation(['medication_id' => ["Medication #{$medicationId} does not exist."]]);
        }

        $boxStmt = $this->pdo->prepare('SELECT id FROM boxes WHERE id = :id');
        $boxStmt->execute([':id' => $boxId]);
        if ($boxStmt->fetch() === false) {
            throw ApiException::validation(['box_id' => ["Box #{$boxId} does not exist."]]);
        }
    }

    private function assertNoActiveBoxOverlap(
        int $boxId,
        string $startDate,
        ?string $endDate,
        ?int $excludeId
    ): void {
        $sql = 'SELECT id, start_date, end_date
                FROM medication_assignments
                WHERE box_id = :box_id
                  AND is_active = 1';
        $params = [':box_id' => $boxId];

        if ($excludeId !== null) {
            $sql .= ' AND id != :exclude_id';
            $params[':exclude_id'] = $excludeId;
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        foreach ($stmt->fetchAll() as $existing) {
            $exStart = (string) $existing['start_date'];
            $exEnd = $existing['end_date'] !== null ? (string) $existing['end_date'] : null;

            $startsBeforeExistingEnds = ($exEnd === null) || ($startDate <= $exEnd);
            $existingStartsBeforeEnds = ($endDate === null) || ($exStart <= $endDate);

            if ($startsBeforeExistingEnds && $existingStartsBeforeEnds) {
                throw ApiException::conflict(
                    "Box #{$boxId} already has an overlapping active medication assignment (#{$existing['id']})."
                );
            }
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatAssignment(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'medication_id' => (int) $row['medication_id'],
            'medication_name' => (string) $row['medication_name'],
            'medication_dosage' => (string) $row['medication_dosage'],
            'box_id' => (int) $row['box_id'],
            'box_number' => (int) $row['box_number'],
            'quantity' => (int) $row['quantity'],
            'start_date' => (string) $row['start_date'],
            'end_date' => $row['end_date'] !== null ? (string) $row['end_date'] : null,
            'is_active' => (int) $row['is_active'] === 1,
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
        ];
    }
}
