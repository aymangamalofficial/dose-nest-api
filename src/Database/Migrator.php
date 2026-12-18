<?php

declare(strict_types=1);

namespace DoseNest\Database;

use DoseNest\Support\Time;
use PDO;
use RuntimeException;

/**
 * Idempotent SQLite schema initializer and baseline data seeder.
 */
final class Migrator
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly string $schemaPath
    ) {
    }

    /**
     * Ensure schema tables exist and exactly 3 boxes + 1 device_status row are seeded.
     */
    public function migrate(): void
    {
        if (!is_file($this->schemaPath)) {
            throw new RuntimeException("Schema file not found: {$this->schemaPath}");
        }

        $sql = file_get_contents($this->schemaPath);
        if ($sql === false) {
            throw new RuntimeException("Unable to read schema file: {$this->schemaPath}");
        }

        $this->pdo->beginTransaction();
        try {
            $this->pdo->exec($sql);
            $this->seedBoxes();
            $this->seedDeviceStatus();
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Quick check to avoid running full DDL on every HTTP request once initialized.
     */
    public function ensureInitialized(): void
    {
        $stmt = $this->pdo->query(
            "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name IN ('boxes', 'medications', 'medication_assignments', 'medication_schedules', 'device_commands', 'dose_logs', 'device_status')"
        );
        $count = (int) $stmt->fetchColumn();

        if ($count < 7) {
            $this->migrate();
            return;
        }

        $boxCount = (int) $this->pdo->query('SELECT COUNT(*) FROM boxes')->fetchColumn();
        $deviceCount = (int) $this->pdo->query('SELECT COUNT(*) FROM device_status')->fetchColumn();
        if ($boxCount < 3 || $deviceCount < 1) {
            $this->migrate();
        }
    }

    private function seedBoxes(): void
    {
        $now = Time::nowUtcString();
        $stmt = $this->pdo->prepare(
            "INSERT OR IGNORE INTO boxes (id, box_number, status, led_status, lock_status, created_at, updated_at)
             VALUES (:id, :box_number, 'idle', 'OFF', 'LOCKED', :created_at, :updated_at)"
        );

        foreach ([1, 2, 3] as $boxNumber) {
            $stmt->execute([
                ':id' => $boxNumber,
                ':box_number' => $boxNumber,
                ':created_at' => $now,
                ':updated_at' => $now,
            ]);
        }
    }

    private function seedDeviceStatus(): void
    {
        $now = Time::nowUtcString();
        $stmt = $this->pdo->prepare(
            "INSERT OR IGNORE INTO device_status (id, is_online, last_seen_at, firmware_version, uptime_seconds, created_at, updated_at)
             VALUES (1, 0, NULL, NULL, NULL, :created_at, :updated_at)"
        );
        $stmt->execute([
            ':created_at' => $now,
            ':updated_at' => $now,
        ]);
    }
}
