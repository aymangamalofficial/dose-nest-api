<?php

declare(strict_types=1);

namespace DoseNest\Services;

use DoseNest\Exceptions\ApiException;
use DoseNest\Support\Time;
use DoseNest\Support\Validator;
use PDO;

/**
 * Medication CRUD business logic.
 */
final class MedicationService
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listMedications(): array
    {
        $rows = $this->pdo->query('SELECT * FROM medications ORDER BY id DESC')->fetchAll();
        return array_map([$this, 'formatMedication'], $rows);
    }

    /**
     * @return array<string, mixed>
     */
    public function getMedication(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM medications WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();

        if ($row === false) {
            throw ApiException::notFound("Medication #{$id} not found.");
        }

        return $this->formatMedication($row);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function createMedication(array $input): array
    {
        $validated = $this->validate($input);
        $now = Time::nowUtcString();

        $stmt = $this->pdo->prepare(
            'INSERT INTO medications (name, dosage, description, created_at, updated_at)
             VALUES (:name, :dosage, :description, :created_at, :updated_at)'
        );
        $stmt->execute([
            ':name' => $validated['name'],
            ':dosage' => $validated['dosage'],
            ':description' => $validated['description'],
            ':created_at' => $now,
            ':updated_at' => $now,
        ]);

        return $this->getMedication((int) $this->pdo->lastInsertId());
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function updateMedication(int $id, array $input): array
    {
        $this->getMedication($id);
        $validated = $this->validate($input);
        $now = Time::nowUtcString();

        $stmt = $this->pdo->prepare(
            'UPDATE medications
             SET name = :name, dosage = :dosage, description = :description, updated_at = :updated_at
             WHERE id = :id'
        );
        $stmt->execute([
            ':name' => $validated['name'],
            ':dosage' => $validated['dosage'],
            ':description' => $validated['description'],
            ':updated_at' => $now,
            ':id' => $id,
        ]);

        return $this->getMedication($id);
    }

    public function deleteMedication(int $id): void
    {
        $this->getMedication($id);

        $assignmentCount = (int) $this->scalar(
            'SELECT COUNT(*) FROM medication_assignments WHERE medication_id = :id',
            [':id' => $id]
        );
        if ($assignmentCount > 0) {
            throw ApiException::conflict('Cannot delete medication while assignments reference it.');
        }

        $logCount = (int) $this->scalar(
            'SELECT COUNT(*) FROM dose_logs WHERE medication_id = :id',
            [':id' => $id]
        );
        if ($logCount > 0) {
            throw ApiException::conflict('Cannot delete medication while dose logs reference it.');
        }

        $stmt = $this->pdo->prepare('DELETE FROM medications WHERE id = :id');
        $stmt->execute([':id' => $id]);
    }

    /**
     * @param array<string, mixed> $input
     * @return array{name: string, dosage: string, description: ?string}
     */
    private function validate(array $input): array
    {
        $errors = [];
        $name = Validator::requireString($input, 'name', $errors, 150);
        $dosage = Validator::requireString($input, 'dosage', $errors, 100);
        $description = Validator::optionalString($input, 'description', $errors, 1000);
        Validator::assertNoErrors($errors);

        return [
            'name' => (string) $name,
            'dosage' => (string) $dosage,
            'description' => $description,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatMedication(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'dosage' => (string) $row['dosage'],
            'description' => $row['description'] !== null ? (string) $row['description'] : null,
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
        ];
    }

    /**
     * @param array<string, mixed> $params
     */
    private function scalar(string $sql, array $params): mixed
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchColumn();
    }
}
