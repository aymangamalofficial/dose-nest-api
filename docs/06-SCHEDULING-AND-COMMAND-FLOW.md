# 06 — Scheduling and Command Flow

## 1. Timezone & Timestamp Policy

- **Application Scheduling Timezone:** `Africa/Cairo` (configured via `APP_TIMEZONE`).
- **Database Storage Format:** All timestamps are stored in **UTC ISO-8601** (`YYYY-MM-DDTHH:MM:SSZ`).
- **Schedule Inputs:** `medication_assignments.start_date` / `end_date` (`YYYY-MM-DD`) and `medication_schedules.scheduled_time` (`HH:MM`) are interpreted in `Africa/Cairo` and converted to UTC via `Time::localDateTimeToUtc()` when evaluating occurrences.
- **Midnight Boundary Safety:** On every evaluation pass, `SchedulingEngine` checks both **yesterday** and **today** in `Africa/Cairo` so a dose scheduled at e.g. `23:58` remains valid across midnight into `00:01` within the grace window.

---

## 2. How Scheduled Doses Are Detected

Schedule evaluation runs automatically inside a SQLite `BEGIN IMMEDIATE` writer transaction whenever the ESP32 polls `GET /api/device/commands/next`.

For each schedule where:
1. `medication_schedules.is_active = 1`
2. `medication_assignments.is_active = 1`
3. Candidate local date `D` satisfies `start_date <= D` and (`end_date IS NULL OR D <= end_date`)
4. ISO weekday of `D` (`1`=Monday .. `7`=Sunday) is present in `days_of_week`

The engine computes `scheduledUtc` and `graceEnd = scheduledUtc + SCHEDULE_GRACE_SECONDS` (default `300` seconds = 5 minutes):

- **`now < scheduledUtc`:** Future dose -> do nothing.
- **`scheduledUtc <= now <= graceEnd`:** **Due now** -> atomically create `dose_logs` (`status = 'pending'`) and `device_commands` (`status = 'pending'`), and set `boxes.status = 'due'` if idle.
- **`now > graceEnd`:** **Expired / Missed** -> do **NOT** create an `OPEN_BOX` command. Expire any unexecuted `pending`/`sent` command for that occurrence to `failed`, and mark the `dose_logs` entry as `missed` (only backfilling a new `missed` log if the schedule already existed before `graceEnd`).

---

## 3. Duplicate Prevention Guarantees

1. **SQLite Writer Lock (`BEGIN IMMEDIATE`):** Concurrent polling requests serialize cleanly on the database transaction lock before evaluating schedules or claiming a command.
2. **Unique Dose Log Constraint:** `dose_logs` defines `UNIQUE (schedule_id, scheduled_at)` combined with `INSERT OR IGNORE`.
3. **Unique Command Occurrence Key:** `device_commands` defines `occurrence_key TEXT NULL UNIQUE` using `"schedule:{schedule_id}:{scheduled_at}"` combined with `INSERT OR IGNORE`.

Even if the ESP32 polls every second for 5 minutes, **at most one `dose_logs` row and one `device_commands` row** are created per scheduled dose occurrence.

---

## 4. Command Lifecycle & Retries

```mermaid
stateDiagram-v2
    [*] --> pending : Due dose detected
    pending --> sent : Claimed by GET /commands/next (attempts += 1)
    sent --> sent : Timeout >= 15s & attempts < max -> Re-delivered (same command_id)
    sent --> executed : POST /complete {status: "executed"}
    sent --> failed : POST /complete {status: "failed"}
    sent --> failed : Grace window expired OR attempts >= max_attempts
    pending --> failed : Grace window expired OR schedule/assignment deleted
```

- **At-least-once delivery with idempotent ACK:** While `status = 'sent'` and `now - sent_at < COMMAND_RETRY_TIMEOUT_SECONDS` (15s), repeated polls return `{"command": null}` so the board is not flooded while executing. If no ACK arrives within 15s and `attempts < COMMAND_MAX_ATTEMPTS` (5), the next poll re-delivers the **same `command_id`**.
- **Exhaustion:** Once `attempts >= COMMAND_MAX_ATTEMPTS` and the retry timeout elapses without ACK, the engine transitions the command and its `pending` dose log to `failed`.

---

## 5. Dose Log Lifecycle

```mermaid
stateDiagram-v2
    [*] --> pending : Dose enters due window
    pending --> opened : ESP32 reports command executed (opened_at set)
    opened --> confirmed : Flutter calls POST /dose-logs/{id}/confirm (confirmed_at set)
    pending --> confirmed : Flutter manually confirms before hardware report
    pending --> missed : Grace window expires before execution
    pending --> failed : ESP32 reports unlock failure or retry timeout exhausted
```

**Critical Separation:** Unlocking a compartment (`opened`) only proves the hardware responded; `confirmed` is reserved strictly for explicit confirmation from the mobile app.

---

## 6. End-to-End Sequence Diagram

```mermaid
sequenceDiagram
    participant App as Flutter App
    participant API as Dose Nest API
    participant DB as SQLite DB
    participant ESP as ESP32 Board

    App->>API: POST /api/schedules (14:00 Cairo)
    API->>DB: Insert medication_schedules
    API-->>App: 201 Created

    Note over ESP,API: At 14:00:05 Africa/Cairo
    ESP->>API: GET /api/device/commands/next
    API->>DB: BEGIN IMMEDIATE -> evaluate schedules
    DB-->>API: Insert dose_log(pending) + command(#15, pending)
    API->>DB: Update command #15 -> sent (attempts=1), COMMIT
    API-->>ESP: 200 OK {command_id: 15, box_number: 2, action: "OPEN", led: "GREEN"}

    ESP->>ESP: Unlock Box 2 + Green LED
    ESP->>API: POST /api/device/commands/15/complete {status: "executed", box_id: 2}
    API->>DB: Update command #15 -> executed, dose_log -> opened, box 2 -> open
    API-->>ESP: 200 OK

    App->>API: GET /api/dose-logs
    API-->>App: Returns dose_log status="opened"
    App->>API: POST /api/dose-logs/{id}/confirm
    API->>DB: Update dose_log -> confirmed (confirmed_at)
    API-->>App: 200 OK
```
