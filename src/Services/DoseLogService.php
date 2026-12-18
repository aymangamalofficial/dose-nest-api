<?php

declare(strict_types=1);

namespace DoseNest\Services;

use DoseNest\Exceptions\ApiException;
use DoseNest\Support\Time;
use DoseNest\Support\Validator;
use PDO;

/**
 * Dose log query and explicit patient intake confirmation service.
 *
 * Important safety invariant: physical box opening sets status = 'opened',
 * whereas 'confirmed' requires explicit confirmation from the mobile app.
 */
final class DoseLogService
{
    public const ALLOWED_STATUSES = ['pending', 'opened', 'confirmed', 'missed', 'failed'];

    public function __construct(
        private readonly PDO $pdo,
        private readonly string $timezone = 'Africa/Cairo'
    ) {
    }

    /**
     * @param array<string, ?string> $filters
     * @return array<string, mixed>
     */
    public function listDoseLogs(array $filters): array
    {
        $errors = [];
        $where = [];
        $params = [];

        if (($filters['date'] ?? null) !== null && $filters['date'] !== '') {
            $date = (string) $filters['date'];
            if (!Validator::isValidDate($date)) {
                $errors['date'][] = 'date must be in YYYY-MM-DD format.';
            } else {
                [$startUtc, $endUtc] = Time::localDateBoundsUtc($date, $this->timezone);
                $where[] = 'dl.scheduled_at >= :date_start AND dl.scheduled_at < :date_end';
                $params[':date_start'] = $startUtc;
                $params[':date_end'] = $endUtc;
            }
        }

        if (($filters['status'] ?? null) !== null && $filters['status'] !== '') {
            $status = strtolower((string) $filters['status']);
            if (!in_array($status, self::ALLOWED_STATUSES, true)) {
                $errors['status'][] = 'status must be one of: ' . implode(', ', self::ALLOWED_STATUSES) . '.';
            } else {
                $where[] = 'dl.status = :status';
                $params[':status'] = $status;
            }
        }

        if (($filters['box_id'] ?? null) !== null && $filters['box_id'] !== '') {
            if (filter_var($filters['box_id'], FILTER_VALIDATE_INT) === false) {
                $errors['box_id'][] = 'box_id must be an integer.';
            } else {
                $boxId = (int) $filters['box_id'];
                if ($boxId < 1 || $boxId > 3) {
                    $errors['box_id'][] = 'box_id must be between 1 and 3.';
                } else {
                    $where[] = 'dl.box_id = :box_id';
                    $params[':box_id'] = $boxId;
                }
            }
        }

        if (($filters['medication_id'] ?? null) !== null && $filters['medication_id'] !== '') {
            if (filter_var($filters['medication_id'], FILTER_VALIDATE_INT) === false || (int) $filters['medication_id'] < 1) {
                $errors['medication_id'][] = 'medication_id must be a positive integer.';
            } else {
                $where[] = 'dl.medication_id = :medication_id';
                $params[':medication_id'] = (int) $filters['medication_id'];
            }
        }

        $page = 1;
        if (($filters['page'] ?? null) !== null && $filters['page'] !== '') {
            if (filter_var($filters['page'], FILTER_VALIDATE_INT) === false || (int) $filters['page'] < 1) {
                $errors['page'][] = 'page must be a positive integer.';
            } else {
                $page = (int) $filters['page'];
            }
        }

        $perPage = 20;
        if (($filters['per_page'] ?? null) !== null && $filters['per_page'] !== '') {
            if (filter_var($filters['per_page'], FILTER_VALIDATE_INT) === false) {
                $errors['per_page'][] = 'per_page must be an integer.';
            } else {
                $perPage = (int) $filters['per_page'];
                if ($perPage < 1 || $perPage > 100) {
                    $errors['per_page'][] = 'per_page must be between 1 and 100.';
                }
            }
        }

        Validator::assertNoErrors($errors);

        $whereSql = $where !== [] ? (' WHERE ' . implode(' AND ', $where)) : '';

        $countStmt = $this->pdo->prepare("SELECT COUNT(*) FROM dose_logs dl{$whereSql}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $offset = ($page - 1) * $perPage;
        $dataSql = "SELECT dl.*,
                           b.box_number,
                           m.name AS medication_name,
                           m.dosage AS medication_dosage
                    FROM dose_logs dl
                    INNER JOIN boxes b ON b.id = dl.box_id
                    INNER JOIN medications m ON m.id = dl.medication_id
                    {$whereSql}
                    ORDER BY dl.scheduled_at DESC, dl.id DESC
                    LIMIT :limit OFFSET :offset";

        $dataStmt = $this->pdo->prepare($dataSql);
        foreach ($params as $key => $val) {
            $dataStmt->bindValue($key, $val);
        }
        $dataStmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $dataStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $dataStmt->execute();

        $items = array_map([$this, 'formatDoseLog'], $dataStmt->fetchAll());
        $totalPages = $total === 0 ? 0 : (int) ceil($total / $perPage);

        return [
            'dose_logs' => $items,
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => $totalPages,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getDoseLog(int $id): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT dl.*,
                    b.box_number,
                    m.name AS medication_name,
                    m.dosage AS medication_dosage
             FROM dose_logs dl
             INNER JOIN boxes b ON b.id = dl.box_id
             INNER JOIN medications m ON m.id = dl.medication_id
             WHERE dl.id = :id'
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();

        if ($row === false) {
            throw ApiException::notFound("Dose log #{$id} not found.");
        }

        return $this->formatDoseLog($row);
    }

    /**
     * Explicitly confirm medication intake from the mobile application.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function confirmIntake(int $id, array $input): array
    {
        $errors = [];
        $notes = Validator::optionalString($input, 'notes', $errors, 500);
        Validator::assertNoErrors($errors);

        $existing = $this->getDoseLog($id);
        if ($existing['status'] === 'confirmed') {
            return $existing;
        }
        if (!in_array($existing['status'], ['opened', 'pending'], true)) {
            throw ApiException::conflict(
                "Dose log #{$id} with status '{$existing['status']}' cannot be marked as confirmed."
            );
        }

        $now = Time::nowUtcString();
        $stmt = $this->pdo->prepare(
            "UPDATE dose_logs
             SET status = 'confirmed',
                 confirmed_at = :confirmed_at,
                 notes = COALESCE(:notes, notes),
                 updated_at = :updated_at
             WHERE id = :id"
        );
        $stmt->execute([
            ':confirmed_at' => $now,
            ':notes' => $notes,
            ':updated_at' => $now,
            ':id' => $id,
        ]);

        return $this->getDoseLog($id);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatDoseLog(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'schedule_id' => $row['schedule_id'] !== null ? (int) $row['schedule_id'] : null,
            'box_id' => (int) $row['box_id'],
            'box_number' => (int) $row['box_number'],
            'medication_id' => (int) $row['medication_id'],
            'medication_name' => (string) $row['medication_name'],
            'medication_dosage' => (string) $row['medication_dosage'],
            'scheduled_at' => (string) $row['scheduled_at'],
            'opened_at' => $row['opened_at'] !== null ? (string) $row['opened_at'] : null,
            'confirmed_at' => $row['confirmed_at'] !== null ? (string) $row['confirmed_at'] : null,
            'status' => (string) $row['status'],
            'notes' => $row['notes'] !== null ? (string) $row['notes'] : null,
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
        ];
    }
}
