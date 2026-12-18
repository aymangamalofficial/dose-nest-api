<?php

declare(strict_types=1);

namespace DoseNest\Services;

use DoseNest\Exceptions\ApiException;
use DoseNest\Support\Time;
use PDO;

/**
 * Box and device status read operations.
 */
final class BoxService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly int $deviceOfflineTimeoutSeconds = 60
    ) {
    }

    /**
     * Return all three boxes with their active medication assignment (if any) and device status.
     *
     * @return array<string, mixed>
     */
    public function listBoxes(): array
    {
        $stmt = $this->pdo->query('SELECT * FROM boxes ORDER BY box_number ASC');
        $rows = $stmt->fetchAll();

        $boxes = [];
        foreach ($rows as $row) {
            $boxes[] = $this->formatBox($row);
        }

        return [
            'boxes' => $boxes,
            'device_status' => $this->getDeviceStatus(),
        ];
    }

    /**
     * Return one box by ID (1, 2, or 3).
     *
     * @return array<string, mixed>
     */
    public function getBox(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM boxes WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();

        if ($row === false) {
            throw ApiException::notFound("Box #{$id} not found.");
        }

        $formatted = $this->formatBox($row);
        $formatted['device_status'] = $this->getDeviceStatus();

        return $formatted;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatBox(array $row): array
    {
        $boxId = (int) $row['id'];
        $activeStmt = $this->pdo->prepare(
            "SELECT
                a.id AS assignment_id,
                a.medication_id,
                a.quantity,
                a.start_date,
                a.end_date,
                m.name AS medication_name,
                m.dosage AS medication_dosage
             FROM medication_assignments a
             INNER JOIN medications m ON m.id = a.medication_id
             WHERE a.box_id = :box_id AND a.is_active = 1
             ORDER BY a.id DESC
             LIMIT 1"
        );
        $activeStmt->execute([':box_id' => $boxId]);
        $assignment = $activeStmt->fetch();

        return [
            'id' => $boxId,
            'box_number' => (int) $row['box_number'],
            'status' => (string) $row['status'],
            'led_status' => (string) $row['led_status'],
            'lock_status' => (string) $row['lock_status'],
            'active_assignment' => $assignment !== false ? [
                'id' => (int) $assignment['assignment_id'],
                'medication_id' => (int) $assignment['medication_id'],
                'medication_name' => (string) $assignment['medication_name'],
                'medication_dosage' => (string) $assignment['medication_dosage'],
                'quantity' => (int) $assignment['quantity'],
                'start_date' => (string) $assignment['start_date'],
                'end_date' => $assignment['end_date'],
            ] : null,
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getDeviceStatus(): array
    {
        $row = $this->pdo->query('SELECT * FROM device_status WHERE id = 1')->fetch();
        if ($row === false) {
            return [
                'is_online' => false,
                'last_seen_at' => null,
                'firmware_version' => null,
                'uptime_seconds' => null,
            ];
        }

        $isOnline = (int) $row['is_online'] === 1;
        $lastSeenAt = $row['last_seen_at'] !== null ? (string) $row['last_seen_at'] : null;

        // Derive staleness dynamically if heartbeat timeout elapsed
        if ($isOnline && $lastSeenAt !== null) {
            $lastSeenTs = Time::parseToUtc($lastSeenAt)->getTimestamp();
            if ((Time::nowUtc()->getTimestamp() - $lastSeenTs) > $this->deviceOfflineTimeoutSeconds) {
                $isOnline = false;
            }
        } elseif ($lastSeenAt === null) {
            $isOnline = false;
        }

        return [
            'is_online' => $isOnline,
            'last_seen_at' => $lastSeenAt,
            'firmware_version' => $row['firmware_version'] !== null ? (string) $row['firmware_version'] : null,
            'uptime_seconds' => $row['uptime_seconds'] !== null ? (int) $row['uptime_seconds'] : null,
            'updated_at' => (string) $row['updated_at'],
        ];
    }
}
