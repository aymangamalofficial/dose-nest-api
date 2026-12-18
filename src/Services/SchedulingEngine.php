<?php

declare(strict_types=1);

namespace DoseNest\Services;

use DoseNest\Support\Time;
use DoseNest\Support\Validator;
use PDO;

/**
 * Evaluates active medication schedules in Africa/Cairo and generates
 * idempotent OPEN_BOX commands and dose logs inside a SQLite transaction.
 *
 * Overdue doses past the grace window are recorded as 'missed' and NEVER
 * trigger an automatic box unlock.
 */
final class SchedulingEngine
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly string $timezone = 'Africa/Cairo',
        private readonly int $graceSeconds = 300,
        private readonly int $commandRetryTimeoutSeconds = 15,
        private readonly int $commandMaxAttempts = 5
    ) {
    }

    /**
     * Evaluate schedules standalone inside a BEGIN IMMEDIATE transaction.
     */
    public function evaluate(): void
    {
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $this->evaluateInTransaction();
            $this->pdo->exec('COMMIT');
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->exec('ROLLBACK');
            }
            throw $e;
        }
    }

    /**
     * Evaluate due and missed schedules within an already-open writer transaction.
     */
    public function evaluateInTransaction(): void
    {
        $nowUtc = Time::nowUtc();
        $nowTs = $nowUtc->getTimestamp();
        $nowUtcStr = Time::formatUtc($nowUtc);

        $nowLocal = Time::nowLocal($this->timezone);
        $todayYmd = $nowLocal->format('Y-m-d');
        $yesterdayLocal = $nowLocal->modify('-1 day');
        $yesterdayYmd = $yesterdayLocal->format('Y-m-d');

        $candidateDates = [
            $yesterdayYmd => (int) $yesterdayLocal->format('N'),
            $todayYmd => (int) $nowLocal->format('N'),
        ];

        // Load active schedules whose assignment overlaps yesterday or today
        $stmt = $this->pdo->prepare(
            "SELECT
                s.id AS schedule_id,
                s.scheduled_time,
                s.days_of_week,
                s.created_at AS schedule_created_at,
                a.id AS assignment_id,
                a.box_id,
                a.medication_id,
                a.start_date,
                a.end_date,
                a.created_at AS assignment_created_at,
                b.box_number
             FROM medication_schedules s
             INNER JOIN medication_assignments a ON a.id = s.assignment_id
             INNER JOIN boxes b ON b.id = a.box_id
             WHERE s.is_active = 1
               AND a.is_active = 1
               AND a.start_date <= :today_ymd
               AND (a.end_date IS NULL OR a.end_date >= :yesterday_ymd)
             ORDER BY s.id ASC"
        );
        $stmt->execute([
            ':today_ymd' => $todayYmd,
            ':yesterday_ymd' => $yesterdayYmd,
        ]);
        $schedules = $stmt->fetchAll();

        foreach ($schedules as $row) {
            $days = Validator::daysStringToArray((string) $row['days_of_week']);
            $startDate = (string) $row['start_date'];
            $endDate = $row['end_date'] !== null ? (string) $row['end_date'] : null;

            $scheduleCreatedTs = Time::parseToUtc((string) $row['schedule_created_at'])->getTimestamp();
            $assignmentCreatedTs = Time::parseToUtc((string) $row['assignment_created_at'])->getTimestamp();
            $effectiveCreatedTs = max($scheduleCreatedTs, $assignmentCreatedTs);

            foreach ($candidateDates as $dateYmd => $weekday) {
                if ($dateYmd < $startDate) {
                    continue;
                }
                if ($endDate !== null && $dateYmd > $endDate) {
                    continue;
                }
                if (!in_array($weekday, $days, true)) {
                    continue;
                }

                $scheduledUtc = Time::localDateTimeToUtc($dateYmd, (string) $row['scheduled_time'], $this->timezone);
                $scheduledTs = $scheduledUtc->getTimestamp();
                $graceEndTs = $scheduledTs + $this->graceSeconds;

                // Future occurrence
                if ($nowTs < $scheduledTs) {
                    continue;
                }

                $scheduledAtStr = Time::formatUtc($scheduledUtc);
                $scheduleId = (int) $row['schedule_id'];
                $boxId = (int) $row['box_id'];
                $boxNumber = (int) $row['box_number'];
                $medicationId = (int) $row['medication_id'];
                $occurrenceKey = "schedule:{$scheduleId}:{$scheduledAtStr}";

                if ($nowTs <= $graceEndTs) {
                    // Within active due window
                    if ($effectiveCreatedTs <= $graceEndTs) {
                        $this->createDueOccurrence(
                            $scheduleId,
                            $boxId,
                            $boxNumber,
                            $medicationId,
                            $scheduledAtStr,
                            $occurrenceKey,
                            $nowUtcStr
                        );
                    }
                } else {
                    // Grace window expired: never auto-open overdue doses
                    $this->handleExpiredOccurrence(
                        $scheduleId,
                        $boxId,
                        $medicationId,
                        $scheduledAtStr,
                        $occurrenceKey,
                        $effectiveCreatedTs <= $graceEndTs,
                        $nowUtcStr
                    );
                }
            }
        }

        $this->expireTimedOutSentCommands($nowTs, $nowUtcStr);
    }

    private function createDueOccurrence(
        int $scheduleId,
        int $boxId,
        int $boxNumber,
        int $medicationId,
        string $scheduledAtStr,
        string $occurrenceKey,
        string $nowUtcStr
    ): void {
        $insertLog = $this->pdo->prepare(
            "INSERT OR IGNORE INTO dose_logs
                (schedule_id, box_id, medication_id, scheduled_at, status, created_at, updated_at)
             VALUES
                (:schedule_id, :box_id, :medication_id, :scheduled_at, 'pending', :created_at, :updated_at)"
        );
        $insertLog->execute([
            ':schedule_id' => $scheduleId,
            ':box_id' => $boxId,
            ':medication_id' => $medicationId,
            ':scheduled_at' => $scheduledAtStr,
            ':created_at' => $nowUtcStr,
            ':updated_at' => $nowUtcStr,
        ]);

        $logStmt = $this->pdo->prepare(
            'SELECT id, status FROM dose_logs WHERE schedule_id = :schedule_id AND scheduled_at = :scheduled_at LIMIT 1'
        );
        $logStmt->execute([
            ':schedule_id' => $scheduleId,
            ':scheduled_at' => $scheduledAtStr,
        ]);
        $doseLog = $logStmt->fetch();
        if ($doseLog === false || $doseLog['status'] !== 'pending') {
            return;
        }

        $payloadJson = (string) json_encode([
            'action' => 'OPEN',
            'led' => 'GREEN',
            'box_number' => $boxNumber,
        ], JSON_UNESCAPED_SLASHES);

        $insertCmd = $this->pdo->prepare(
            "INSERT OR IGNORE INTO device_commands
                (schedule_id, dose_log_id, box_id, command_type, payload, occurrence_key, status, attempts, created_at)
             VALUES
                (:schedule_id, :dose_log_id, :box_id, 'OPEN_BOX', :payload, :occurrence_key, 'pending', 0, :created_at)"
        );
        $insertCmd->execute([
            ':schedule_id' => $scheduleId,
            ':dose_log_id' => (int) $doseLog['id'],
            ':box_id' => $boxId,
            ':payload' => $payloadJson,
            ':occurrence_key' => $occurrenceKey,
            ':created_at' => $nowUtcStr,
        ]);

        if ($insertCmd->rowCount() > 0) {
            $boxStmt = $this->pdo->prepare(
                "UPDATE boxes SET status = 'due', updated_at = :updated_at WHERE id = :id AND status = 'idle'"
            );
            $boxStmt->execute([
                ':updated_at' => $nowUtcStr,
                ':id' => $boxId,
            ]);
        }
    }

    private function handleExpiredOccurrence(
        int $scheduleId,
        int $boxId,
        int $medicationId,
        string $scheduledAtStr,
        string $occurrenceKey,
        bool $existedBeforeWindowEnd,
        string $nowUtcStr
    ): void {
        // Expire any unexecuted commands for this occurrence
        $failCmd = $this->pdo->prepare(
            "UPDATE device_commands
             SET status = 'failed',
                 error_message = 'Schedule grace window expired before device execution'
             WHERE occurrence_key = :occurrence_key
               AND status IN ('pending', 'sent')"
        );
        $failCmd->execute([':occurrence_key' => $occurrenceKey]);

        // Transition any pending dose_log to missed
        $missExisting = $this->pdo->prepare(
            "UPDATE dose_logs
             SET status = 'missed',
                 notes = COALESCE(notes, 'Schedule grace window expired before execution'),
                 updated_at = :updated_at
             WHERE schedule_id = :schedule_id
               AND scheduled_at = :scheduled_at
               AND status = 'pending'"
        );
        $missExisting->execute([
            ':updated_at' => $nowUtcStr,
            ':schedule_id' => $scheduleId,
            ':scheduled_at' => $scheduledAtStr,
        ]);

        // If the schedule existed before the window expired and no log was created yet (e.g., device was offline)
        if ($existedBeforeWindowEnd) {
            $insertMissed = $this->pdo->prepare(
                "INSERT OR IGNORE INTO dose_logs
                    (schedule_id, box_id, medication_id, scheduled_at, status, notes, created_at, updated_at)
                 VALUES
                    (:schedule_id, :box_id, :medication_id, :scheduled_at, 'missed', 'Schedule window missed', :created_at, :updated_at)"
            );
            $insertMissed->execute([
                ':schedule_id' => $scheduleId,
                ':box_id' => $boxId,
                ':medication_id' => $medicationId,
                ':scheduled_at' => $scheduledAtStr,
                ':created_at' => $nowUtcStr,
                ':updated_at' => $nowUtcStr,
            ]);
        }

        // Reset box status from 'due' back to 'idle' if no other active pending/sent command remains for that box
        $resetBox = $this->pdo->prepare(
            "UPDATE boxes
             SET status = 'idle', updated_at = :updated_at
             WHERE id = :box_id
               AND status = 'due'
               AND NOT EXISTS (
                   SELECT 1 FROM device_commands
                   WHERE box_id = :box_id_check AND status IN ('pending', 'sent')
               )"
        );
        $resetBox->execute([
            ':updated_at' => $nowUtcStr,
            ':box_id' => $boxId,
            ':box_id_check' => $boxId,
        ]);
    }

    private function expireTimedOutSentCommands(int $nowTs, string $nowUtcStr): void
    {
        $cutoffStr = Time::formatUtc(
            (new \DateTimeImmutable('@' . ($nowTs - $this->commandRetryTimeoutSeconds)))
        );

        $stmt = $this->pdo->prepare(
            "SELECT id, dose_log_id
             FROM device_commands
             WHERE status = 'sent'
               AND attempts >= :max_attempts
               AND sent_at IS NOT NULL
               AND sent_at <= :cutoff"
        );
        $stmt->execute([
            ':max_attempts' => $this->commandMaxAttempts,
            ':cutoff' => $cutoffStr,
        ]);

        foreach ($stmt->fetchAll() as $cmd) {
            $updCmd = $this->pdo->prepare(
                "UPDATE device_commands
                 SET status = 'failed',
                     error_message = 'Command delivery failed after maximum retry attempts'
                 WHERE id = :id"
            );
            $updCmd->execute([':id' => (int) $cmd['id']]);

            if ($cmd['dose_log_id'] !== null) {
                $updLog = $this->pdo->prepare(
                    "UPDATE dose_logs
                     SET status = 'failed',
                         notes = COALESCE(notes, 'Command delivery timed out after max retries'),
                         updated_at = :updated_at
                     WHERE id = :id AND status = 'pending'"
                );
                $updLog->execute([
                    ':updated_at' => $nowUtcStr,
                    ':id' => (int) $cmd['dose_log_id'],
                ]);
            }
        }
    }
}
