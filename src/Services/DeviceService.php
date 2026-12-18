<?php

declare(strict_types=1);

namespace DoseNest\Services;

use DoseNest\Exceptions\ApiException;
use DoseNest\Support\Time;
use DoseNest\Support\Validator;
use PDO;

/**
 * Embedded ESP32 communication service: command polling, execution ACKs,
 * heartbeats, and box status updates.
 */
final class DeviceService
{
    private const ALLOWED_LED_STATUSES = ['OFF', 'GREEN', 'RED', 'YELLOW', 'BLUE'];
    private const ALLOWED_LOCK_STATUSES = ['LOCKED', 'UNLOCKED', 'UNKNOWN', 'ERROR'];

    public function __construct(
        private readonly PDO $pdo,
        private readonly SchedulingEngine $schedulingEngine,
        private readonly int $commandRetryTimeoutSeconds = 15,
        private readonly int $commandMaxAttempts = 5
    ) {
    }

    /**
     * Evaluate due schedules, then return the next deliverable command (or retry an unacknowledged lease).
     *
     * @return array<string, mixed>
     */
    public function getNextCommand(): array
    {
        $nowUtc = Time::nowUtc();
        $nowUtcStr = Time::formatUtc($nowUtc);
        $retryCutoffStr = Time::formatUtc(
            (new \DateTimeImmutable('@' . ($nowUtc->getTimestamp() - $this->commandRetryTimeoutSeconds)))
        );

        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $this->schedulingEngine->evaluateInTransaction();

            // 1. Prefer retrying an unacknowledged 'sent' command whose retry lease expired
            $retryStmt = $this->pdo->prepare(
                "SELECT c.*, b.box_number
                 FROM device_commands c
                 INNER JOIN boxes b ON b.id = c.box_id
                 WHERE c.status = 'sent'
                   AND c.attempts < :max_attempts
                   AND c.sent_at IS NOT NULL
                   AND c.sent_at <= :cutoff
                 ORDER BY c.id ASC
                 LIMIT 1"
            );
            $retryStmt->execute([
                ':max_attempts' => $this->commandMaxAttempts,
                ':cutoff' => $retryCutoffStr,
            ]);
            $cmd = $retryStmt->fetch();

            // 2. Otherwise pick the oldest pending command
            if ($cmd === false) {
                $pendingStmt = $this->pdo->query(
                    "SELECT c.*, b.box_number
                     FROM device_commands c
                     INNER JOIN boxes b ON b.id = c.box_id
                     WHERE c.status = 'pending'
                     ORDER BY c.id ASC
                     LIMIT 1"
                );
                $cmd = $pendingStmt->fetch();
            }

            if ($cmd === false) {
                $this->pdo->exec('COMMIT');
                return ['command' => null];
            }

            $newAttempts = (int) $cmd['attempts'] + 1;
            $updateStmt = $this->pdo->prepare(
                "UPDATE device_commands
                 SET status = 'sent',
                     sent_at = :sent_at,
                     attempts = :attempts
                 WHERE id = :id"
            );
            $updateStmt->execute([
                ':sent_at' => $nowUtcStr,
                ':attempts' => $newAttempts,
                ':id' => (int) $cmd['id'],
            ]);

            $this->pdo->exec('COMMIT');
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->exec('ROLLBACK');
            }
            throw $e;
        }

        $payload = json_decode((string) $cmd['payload'], true);
        if (!is_array($payload)) {
            $payload = [];
        }

        return [
            'command_id' => (int) $cmd['id'],
            'box_id' => (int) $cmd['box_id'],
            'box_number' => (int) $cmd['box_number'],
            'action' => (string) ($payload['action'] ?? 'OPEN'),
            'led' => (string) ($payload['led'] ?? 'GREEN'),
            'attempts' => $newAttempts,
            'created_at' => (string) $cmd['created_at'],
        ];
    }

    /**
     * Acknowledge command execution (executed or failed) from the embedded device.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function completeCommand(int $commandId, array $input): array
    {
        $errors = [];
        $status = Validator::requireEnum($input, 'status', ['executed', 'failed'], $errors, false);

        $providedBoxId = null;
        if (array_key_exists('box_id', $input) && $input['box_id'] !== null) {
            $providedBoxId = Validator::requireInt($input, 'box_id', $errors, 1, 3);
        }

        $executedAtUtc = Time::nowUtcString();
        if (array_key_exists('executed_at', $input) && $input['executed_at'] !== null && $input['executed_at'] !== '') {
            if (!is_string($input['executed_at'])) {
                $errors['executed_at'][] = 'executed_at must be an ISO-8601 datetime string.';
            } else {
                try {
                    $executedAtUtc = Time::formatUtc(Time::parseToUtc(trim($input['executed_at'])));
                } catch (\InvalidArgumentException) {
                    $errors['executed_at'][] = 'executed_at must be a valid ISO-8601 datetime string.';
                }
            }
        }

        $errorMessage = Validator::optionalString($input, 'error_message', $errors, 500);
        Validator::assertNoErrors($errors);

        $nowUtcStr = Time::nowUtcString();

        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $stmt = $this->pdo->prepare('SELECT * FROM device_commands WHERE id = :id');
            $stmt->execute([':id' => $commandId]);
            $cmd = $stmt->fetch();

            if ($cmd === false) {
                $this->pdo->exec('ROLLBACK');
                throw ApiException::notFound("Device command #{$commandId} not found.");
            }

            if ($providedBoxId !== null && $providedBoxId !== (int) $cmd['box_id']) {
                $this->pdo->exec('ROLLBACK');
                throw ApiException::validation([
                    'box_id' => ["Provided box_id ({$providedBoxId}) does not match command box_id ({$cmd['box_id']})."],
                ]);
            }

            // Idempotent ACK handling for safe embedded retries
            if ($cmd['status'] === $status) {
                $this->pdo->exec('COMMIT');
                return $this->formatCommandResult($cmd);
            }

            if (in_array($cmd['status'], ['executed', 'failed'], true)) {
                $this->pdo->exec('ROLLBACK');
                throw ApiException::conflict(
                    "Command #{$commandId} is already finalized with status '{$cmd['status']}'."
                );
            }

            $updCmd = $this->pdo->prepare(
                'UPDATE device_commands
                 SET status = :status,
                     executed_at = :executed_at,
                     error_message = :error_message
                 WHERE id = :id'
            );
            $updCmd->execute([
                ':status' => $status,
                ':executed_at' => $status === 'executed' ? $executedAtUtc : $nowUtcStr,
                ':error_message' => $status === 'failed' ? ($errorMessage ?? 'Device reported execution failure') : null,
                ':id' => $commandId,
            ]);

            if ($cmd['dose_log_id'] !== null) {
                $doseLogId = (int) $cmd['dose_log_id'];
                if ($status === 'executed') {
                    // IMPORTANT: Opening a box marks 'opened', NEVER 'confirmed'
                    $updLog = $this->pdo->prepare(
                        "UPDATE dose_logs
                         SET status = 'opened',
                             opened_at = :opened_at,
                             updated_at = :updated_at
                         WHERE id = :id AND status IN ('pending', 'opened')"
                    );
                    $updLog->execute([
                        ':opened_at' => $executedAtUtc,
                        ':updated_at' => $nowUtcStr,
                        ':id' => $doseLogId,
                    ]);
                } else {
                    $updLog = $this->pdo->prepare(
                        "UPDATE dose_logs
                         SET status = 'failed',
                             notes = COALESCE(:notes, notes),
                             updated_at = :updated_at
                         WHERE id = :id AND status = 'pending'"
                    );
                    $updLog->execute([
                        ':notes' => $errorMessage ?? 'Device failed to unlock box',
                        ':updated_at' => $nowUtcStr,
                        ':id' => $doseLogId,
                    ]);
                }
            }

            $boxUpdate = $this->pdo->prepare(
                'UPDATE boxes
                 SET status = :status,
                     led_status = :led_status,
                     lock_status = :lock_status,
                     updated_at = :updated_at
                 WHERE id = :id'
            );
            if ($status === 'executed') {
                $boxUpdate->execute([
                    ':status' => 'open',
                    ':led_status' => 'GREEN',
                    ':lock_status' => 'UNLOCKED',
                    ':updated_at' => $nowUtcStr,
                    ':id' => (int) $cmd['box_id'],
                ]);
            } else {
                $boxUpdate->execute([
                    ':status' => 'error',
                    ':led_status' => 'RED',
                    ':lock_status' => 'ERROR',
                    ':updated_at' => $nowUtcStr,
                    ':id' => (int) $cmd['box_id'],
                ]);
            }

            $stmt->execute([':id' => $commandId]);
            $updatedCmd = $stmt->fetch();
            $this->pdo->exec('COMMIT');
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->exec('ROLLBACK');
            }
            throw $e;
        }

        return $this->formatCommandResult($updatedCmd);
    }

    /**
     * Record embedded device heartbeat.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function heartbeat(array $input): array
    {
        $errors = [];
        $firmwareVersion = Validator::optionalString($input, 'firmware_version', $errors, 64);

        $uptimeSeconds = null;
        if (array_key_exists('uptime_seconds', $input) && $input['uptime_seconds'] !== null) {
            $uptimeSeconds = Validator::requireInt($input, 'uptime_seconds', $errors, 0, 2147483647);
        }

        Validator::assertNoErrors($errors);

        $now = Time::nowUtcString();
        $stmt = $this->pdo->prepare(
            'UPDATE device_status
             SET is_online = 1,
                 last_seen_at = :last_seen_at,
                 firmware_version = COALESCE(:firmware_version, firmware_version),
                 uptime_seconds = COALESCE(:uptime_seconds, uptime_seconds),
                 updated_at = :updated_at
             WHERE id = 1'
        );
        $stmt->execute([
            ':last_seen_at' => $now,
            ':firmware_version' => $firmwareVersion,
            ':uptime_seconds' => $uptimeSeconds,
            ':updated_at' => $now,
        ]);

        $row = $this->pdo->query('SELECT * FROM device_status WHERE id = 1')->fetch();
        return [
            'is_online' => (int) $row['is_online'] === 1,
            'last_seen_at' => $row['last_seen_at'],
            'firmware_version' => $row['firmware_version'],
            'uptime_seconds' => $row['uptime_seconds'] !== null ? (int) $row['uptime_seconds'] : null,
            'updated_at' => (string) $row['updated_at'],
        ];
    }

    /**
     * Update physical LED and lock states reported by the embedded board.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function reportBoxesStatus(array $input): array
    {
        $errors = [];
        if (!array_key_exists('boxes', $input) || !is_array($input['boxes']) || $input['boxes'] === []) {
            throw ApiException::validation(['boxes' => ['boxes must be a non-empty array of box status objects.']]);
        }

        if (count($input['boxes']) > 3) {
            throw ApiException::validation(['boxes' => ['At most 3 boxes can be reported.']]);
        }

        $validatedItems = [];
        $seenNumbers = [];

        foreach ($input['boxes'] as $idx => $item) {
            if (!is_array($item)) {
                $errors["boxes.{$idx}"][] = 'Each box entry must be an object.';
                continue;
            }

            $itemErrors = [];
            $boxNumber = Validator::requireInt($item, 'box_number', $itemErrors, 1, 3);
            $ledStatus = Validator::requireEnum($item, 'led_status', self::ALLOWED_LED_STATUSES, $itemErrors, true);
            $lockStatus = Validator::requireEnum($item, 'lock_status', self::ALLOWED_LOCK_STATUSES, $itemErrors, true);

            foreach ($itemErrors as $field => $msgs) {
                $errors["boxes.{$idx}.{$field}"] = $msgs;
            }

            if ($boxNumber !== null) {
                if (isset($seenNumbers[$boxNumber])) {
                    $errors["boxes.{$idx}.box_number"][] = "Duplicate box_number {$boxNumber} in request.";
                } else {
                    $seenNumbers[$boxNumber] = true;
                }
            }

            if ($itemErrors === []) {
                $validatedItems[] = [
                    'box_number' => (int) $boxNumber,
                    'led_status' => (string) $ledStatus,
                    'lock_status' => (string) $lockStatus,
                ];
            }
        }

        Validator::assertNoErrors($errors);

        $now = Time::nowUtcString();
        $this->pdo->beginTransaction();
        try {
            $upd = $this->pdo->prepare(
                'UPDATE boxes
                 SET status = :status,
                     led_status = :led_status,
                     lock_status = :lock_status,
                     updated_at = :updated_at
                 WHERE box_number = :box_number'
            );

            foreach ($validatedItems as $item) {
                $derivedStatus = match ($item['lock_status']) {
                    'ERROR' => 'error',
                    'UNLOCKED' => 'open',
                    default => 'idle',
                };

                $upd->execute([
                    ':status' => $derivedStatus,
                    ':led_status' => $item['led_status'],
                    ':lock_status' => $item['lock_status'],
                    ':updated_at' => $now,
                    ':box_number' => $item['box_number'],
                ]);
            }

            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        $rows = $this->pdo->query('SELECT * FROM boxes ORDER BY box_number ASC')->fetchAll();
        return [
            'boxes' => array_map(static fn (array $r): array => [
                'id' => (int) $r['id'],
                'box_number' => (int) $r['box_number'],
                'status' => (string) $r['status'],
                'led_status' => (string) $r['led_status'],
                'lock_status' => (string) $r['lock_status'],
                'updated_at' => (string) $r['updated_at'],
            ], $rows),
        ];
    }

    /**
     * @param array<string, mixed> $cmd
     * @return array<string, mixed>
     */
    private function formatCommandResult(array $cmd): array
    {
        return [
            'command_id' => (int) $cmd['id'],
            'box_id' => (int) $cmd['box_id'],
            'dose_log_id' => $cmd['dose_log_id'] !== null ? (int) $cmd['dose_log_id'] : null,
            'status' => (string) $cmd['status'],
            'executed_at' => $cmd['executed_at'],
            'error_message' => $cmd['error_message'],
        ];
    }
}
