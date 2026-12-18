<?php

declare(strict_types=1);

namespace DoseNest\Services;

use DoseNest\Exceptions\ApiException;
use DoseNest\Support\Time;
use DoseNest\Support\Validator;
use PDO;

/**
 * Medication schedule CRUD and validation service.
 */
final class ScheduleService
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listSchedules(?int $assignmentId = null, ?bool $activeOnly = null): array
    {
        $where = [];
        $params = [];

        if ($assignmentId !== null) {
            $where[] = 's.assignment_id = :assignment_id';
            $params[':assignment_id'] = $assignmentId;
        }
        if ($activeOnly !== null) {
            $where[] = 's.is_active = :is_active';
            $params[':is_active'] = $activeOnly ? 1 : 0;
        }

        $sql = 'SELECT s.*,
                       a.box_id,
                       a.medication_id,
                       a.start_date,
                       a.end_date,
                       a.is_active AS assignment_is_active,
                       b.box_number,
                       m.name AS medication_name,
                       m.dosage AS medication_dosage
                FROM medication_schedules s
                INNER JOIN medication_assignments a ON a.id = s.assignment_id
                INNER JOIN boxes b ON b.id = a.box_id
                INNER JOIN medications m ON m.id = a.medication_id';

        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' ORDER BY s.scheduled_time ASC, s.id ASC';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return array_map([$this, 'formatSchedule'], $stmt->fetchAll());
    }

    /**
     * @return array<string, mixed>
     */
    public function getSchedule(int $id): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT s.*,
                    a.box_id,
                    a.medication_id,
                    a.start_date,
                    a.end_date,
                    a.is_active AS assignment_is_active,
                    b.box_number,
                    m.name AS medication_name,
                    m.dosage AS medication_dosage
             FROM medication_schedules s
             INNER JOIN medication_assignments a ON a.id = s.assignment_id
             INNER JOIN boxes b ON b.id = a.box_id
             INNER JOIN medications m ON m.id = a.medication_id
             WHERE s.id = :id'
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();

        if ($row === false) {
            throw ApiException::notFound("Schedule #{$id} not found.");
        }

        return $this->formatSchedule($row);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function createSchedule(array $input): array
    {
        $data = $this->validate($input);
        $this->assertAssignmentExists($data['assignment_id']);

        if ($data['is_active']) {
            $this->assertNoDuplicateSlot($data['assignment_id'], $data['scheduled_time'], $data['days_of_week'], null);
        }

        $now = Time::nowUtcString();
        $stmt = $this->pdo->prepare(
            'INSERT INTO medication_schedules
                (assignment_id, scheduled_time, days_of_week, is_active, created_at, updated_at)
             VALUES
                (:assignment_id, :scheduled_time, :days_of_week, :is_active, :created_at, :updated_at)'
        );
        $stmt->execute([
            ':assignment_id' => $data['assignment_id'],
            ':scheduled_time' => $data['scheduled_time'],
            ':days_of_week' => $data['days_of_week'],
            ':is_active' => $data['is_active'] ? 1 : 0,
            ':created_at' => $now,
            ':updated_at' => $now,
        ]);

        return $this->getSchedule((int) $this->pdo->lastInsertId());
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function updateSchedule(int $id, array $input): array
    {
        $this->getSchedule($id);
        $data = $this->validate($input);
        $this->assertAssignmentExists($data['assignment_id']);

        if ($data['is_active']) {
            $this->assertNoDuplicateSlot($data['assignment_id'], $data['scheduled_time'], $data['days_of_week'], $id);
        }

        $now = Time::nowUtcString();
        $stmt = $this->pdo->prepare(
            'UPDATE medication_schedules
             SET assignment_id = :assignment_id,
                 scheduled_time = :scheduled_time,
                 days_of_week = :days_of_week,
                 is_active = :is_active,
                 updated_at = :updated_at
             WHERE id = :id'
        );
        $stmt->execute([
            ':assignment_id' => $data['assignment_id'],
            ':scheduled_time' => $data['scheduled_time'],
            ':days_of_week' => $data['days_of_week'],
            ':is_active' => $data['is_active'] ? 1 : 0,
            ':updated_at' => $now,
            ':id' => $id,
        ]);

        return $this->getSchedule($id);
    }

    public function deleteSchedule(int $id): void
    {
        $this->getSchedule($id);

        $this->pdo->beginTransaction();
        try {
            $cancelStmt = $this->pdo->prepare(
                "UPDATE device_commands
                 SET status = 'failed', error_message = 'Schedule was deleted'
                 WHERE status = 'pending' AND schedule_id = :schedule_id"
            );
            $cancelStmt->execute([':schedule_id' => $id]);

            $delStmt = $this->pdo->prepare('DELETE FROM medication_schedules WHERE id = :id');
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
     * @return array{assignment_id: int, scheduled_time: string, days_of_week: string, is_active: bool}
     */
    private function validate(array $input): array
    {
        $errors = [];
        $assignmentId = Validator::requireInt($input, 'assignment_id', $errors, 1);
        $scheduledTime = Validator::requireTime($input, 'scheduled_time', $errors);
        $daysOfWeek = Validator::parseDaysOfWeek($input, 'days_of_week', $errors);
        $isActive = Validator::optionalBool($input, 'is_active', $errors, true);
        Validator::assertNoErrors($errors);

        return [
            'assignment_id' => (int) $assignmentId,
            'scheduled_time' => (string) $scheduledTime,
            'days_of_week' => $daysOfWeek,
            'is_active' => $isActive,
        ];
    }

    private function assertAssignmentExists(int $assignmentId): void
    {
        $stmt = $this->pdo->prepare('SELECT id FROM medication_assignments WHERE id = :id');
        $stmt->execute([':id' => $assignmentId]);
        if ($stmt->fetch() === false) {
            throw ApiException::validation(['assignment_id' => ["Assignment #{$assignmentId} does not exist."]]);
        }
    }

    private function assertNoDuplicateSlot(
        int $assignmentId,
        string $scheduledTime,
        string $daysCsv,
        ?int $excludeId
    ): void {
        $sql = 'SELECT id, days_of_week
                FROM medication_schedules
                WHERE assignment_id = :assignment_id
                  AND scheduled_time = :scheduled_time
                  AND is_active = 1';
        $params = [
            ':assignment_id' => $assignmentId,
            ':scheduled_time' => $scheduledTime,
        ];
        if ($excludeId !== null) {
            $sql .= ' AND id != :exclude_id';
            $params[':exclude_id'] = $excludeId;
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        $newDays = Validator::daysStringToArray($daysCsv);
        foreach ($stmt->fetchAll() as $existing) {
            $existingDays = Validator::daysStringToArray((string) $existing['days_of_week']);
            if (array_intersect($newDays, $existingDays) !== []) {
                throw ApiException::conflict(
                    "Assignment #{$assignmentId} already has an active schedule at {$scheduledTime} on overlapping weekday(s)."
                );
            }
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatSchedule(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'assignment_id' => (int) $row['assignment_id'],
            'box_id' => (int) $row['box_id'],
            'box_number' => (int) $row['box_number'],
            'medication_id' => (int) $row['medication_id'],
            'medication_name' => (string) $row['medication_name'],
            'medication_dosage' => (string) $row['medication_dosage'],
            'scheduled_time' => (string) $row['scheduled_time'],
            'days_of_week' => Validator::daysStringToArray((string) $row['days_of_week']),
            'is_active' => (int) $row['is_active'] === 1,
            'assignment_is_active' => (int) $row['assignment_is_active'] === 1,
            'start_date' => (string) $row['start_date'],
            'end_date' => $row['end_date'] !== null ? (string) $row['end_date'] : null,
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
        ];
    }
}
