# 02 — Database Schema

The database is SQLite 3, defined authoritatively in [schema.sql](file:///c:/xampp/htdocs/Dose%20Nest%20API/database/schema.sql) and initialized idempotently via [init.php](file:///c:/xampp/htdocs/Dose%20Nest%20API/database/init.php) or [Migrator.php](file:///c:/xampp/htdocs/Dose%20Nest%20API/src/Database/Migrator.php).

Every connection enables:
- `PRAGMA foreign_keys = ON`
- `PRAGMA busy_timeout = 5000`
- `PRAGMA journal_mode = WAL` (file-backed databases)

All timestamps (`created_at`, `updated_at`, `scheduled_at`, `opened_at`, `confirmed_at`, `sent_at`, `executed_at`, `last_seen_at`) are stored as **UTC ISO-8601 strings** (`YYYY-MM-DDTHH:MM:SSZ`).

---

## Entity Relationship Diagram

```mermaid
erDiagram
    boxes {
        INTEGER id PK
        INTEGER box_number UK
        TEXT status
        TEXT led_status
        TEXT lock_status
        TEXT created_at
        TEXT updated_at
    }

    medications {
        INTEGER id PK
        TEXT name
        TEXT dosage
        TEXT description
        TEXT created_at
        TEXT updated_at
    }

    medication_assignments {
        INTEGER id PK
        INTEGER medication_id FK
        INTEGER box_id FK
        INTEGER quantity
        TEXT start_date
        TEXT end_date
        INTEGER is_active
        TEXT created_at
        TEXT updated_at
    }

    medication_schedules {
        INTEGER id PK
        INTEGER assignment_id FK
        TEXT scheduled_time
        TEXT days_of_week
        INTEGER is_active
        TEXT created_at
        TEXT updated_at
    }

    dose_logs {
        INTEGER id PK
        INTEGER schedule_id FK
        INTEGER box_id FK
        INTEGER medication_id FK
        TEXT scheduled_at
        TEXT opened_at
        TEXT confirmed_at
        TEXT status
        TEXT notes
        TEXT created_at
        TEXT updated_at
    }

    device_commands {
        INTEGER id PK
        INTEGER schedule_id FK
        INTEGER dose_log_id FK
        INTEGER box_id FK
        TEXT command_type
        TEXT payload
        TEXT occurrence_key UK
        TEXT status
        INTEGER attempts
        TEXT created_at
        TEXT sent_at
        TEXT executed_at
        TEXT error_message
    }

    device_status {
        INTEGER id PK
        INTEGER is_online
        TEXT last_seen_at
        TEXT firmware_version
        INTEGER uptime_seconds
        TEXT created_at
        TEXT updated_at
    }

    medications ||--o{ medication_assignments : "assigned in"
    boxes ||--o{ medication_assignments : "holds"
    medication_assignments ||--o{ medication_schedules : "has"
    medication_schedules ||--o{ dose_logs : "generates"
    boxes ||--o{ dose_logs : "for"
    medications ||--o{ dose_logs : "tracks"
    medication_schedules ||--o{ device_commands : "triggers"
    dose_logs ||--o{ device_commands : "linked to"
    boxes ||--o{ device_commands : "targets"
```

---

## Table Specifications

### 1. `boxes`

Represents the three physical compartments. Automatically seeded with `box_number` `1`, `2`, `3` (`id` `1`, `2`, `3`).

| Column | Type | Constraints | Description |
| :--- | :--- | :--- | :--- |
| `id` | `INTEGER` | `PRIMARY KEY AUTOINCREMENT` | Unique box ID (`1`, `2`, `3`). |
| `box_number` | `INTEGER` | `NOT NULL UNIQUE CHECK (box_number IN (1, 2, 3))` | Physical compartment number printed on hardware. |
| `status` | `TEXT` | `NOT NULL DEFAULT 'idle' CHECK (status IN ('idle', 'due', 'open', 'error'))` | High-level logical box state. |
| `led_status` | `TEXT` | `NOT NULL DEFAULT 'OFF' CHECK (led_status IN ('OFF', 'GREEN', 'RED', 'YELLOW', 'BLUE'))` | Last known LED indicator state. |
| `lock_status` | `TEXT` | `NOT NULL DEFAULT 'LOCKED' CHECK (lock_status IN ('LOCKED', 'UNLOCKED', 'UNKNOWN', 'ERROR'))` | Last known physical lock state. |
| `created_at` | `TEXT` | `NOT NULL` | UTC ISO-8601 creation timestamp. |
| `updated_at` | `TEXT` | `NOT NULL` | UTC ISO-8601 last update timestamp. |

**Example Record:**
```json
{
  "id": 2,
  "box_number": 2,
  "status": "open",
  "led_status": "GREEN",
  "lock_status": "UNLOCKED",
  "created_at": "2026-12-18T03:00:00Z",
  "updated_at": "2026-12-18T12:00:05Z"
}
```

---

### 2. `medications`

Catalog of medicines managed by the Flutter app.

| Column | Type | Constraints | Description |
| :--- | :--- | :--- | :--- |
| `id` | `INTEGER` | `PRIMARY KEY AUTOINCREMENT` | Unique medication ID. |
| `name` | `TEXT` | `NOT NULL` | Medicine name (max 150 chars validated in API). |
| `dosage` | `TEXT` | `NOT NULL` | Dosage string, e.g. `"500mg"` (max 100 chars). |
| `description` | `TEXT` | `NULL` | Optional instructions/notes (max 1000 chars). |
| `created_at` | `TEXT` | `NOT NULL` | UTC ISO-8601 creation timestamp. |
| `updated_at` | `TEXT` | `NOT NULL` | UTC ISO-8601 last update timestamp. |

**Example Record:**
```json
{
  "id": 1,
  "name": "Metformin",
  "dosage": "500mg",
  "description": "Take after breakfast",
  "created_at": "2026-12-18T08:00:00Z",
  "updated_at": "2026-12-18T08:00:00Z"
}
```

---

### 3. `medication_assignments`

Links a medication to one of the three physical boxes over a local `Africa/Cairo` date range.

| Column | Type | Constraints | Description |
| :--- | :--- | :--- | :--- |
| `id` | `INTEGER` | `PRIMARY KEY AUTOINCREMENT` | Unique assignment ID. |
| `medication_id` | `INTEGER` | `NOT NULL`, `FK -> medications(id) ON DELETE RESTRICT` | Assigned medicine. |
| `box_id` | `INTEGER` | `NOT NULL`, `FK -> boxes(id) ON DELETE RESTRICT` | Target physical box (`1..3`). |
| `quantity` | `INTEGER` | `NOT NULL DEFAULT 1 CHECK (quantity >= 0)` | Remaining/initial pill count. |
| `start_date` | `TEXT` | `NOT NULL` | Start date `YYYY-MM-DD` in `Africa/Cairo`. |
| `end_date` | `TEXT` | `NULL CHECK (end_date IS NULL OR end_date >= start_date)` | Optional inclusive end date `YYYY-MM-DD`. |
| `is_active` | `INTEGER` | `NOT NULL DEFAULT 1 CHECK (is_active IN (0, 1))` | `1` active, `0` paused/archived. |
| `created_at` | `TEXT` | `NOT NULL` | UTC ISO-8601 creation timestamp. |
| `updated_at` | `TEXT` | `NOT NULL` | UTC ISO-8601 last update timestamp. |

**Design Assumption:** One box holds **at most one active assignment** for overlapping dates (`AssignmentService` rejects overlapping active assignments on the same `box_id` with HTTP `409`). Because the table is normalized as a join entity, multi-medicine compartments can be supported later simply by removing that application-level overlap check.

**Indexes:**
- `idx_assignments_box_active` on `(box_id, is_active)`
- `idx_assignments_medication` on `(medication_id)`

---

### 4. `medication_schedules`

Defines recurring daily or weekday times (in `Africa/Cairo`) for an assignment.

| Column | Type | Constraints | Description |
| :--- | :--- | :--- | :--- |
| `id` | `INTEGER` | `PRIMARY KEY AUTOINCREMENT` | Unique schedule ID. |
| `assignment_id` | `INTEGER` | `NOT NULL`, `FK -> medication_assignments(id) ON DELETE CASCADE` | Parent assignment. |
| `scheduled_time` | `TEXT` | `NOT NULL` | 24-hour `HH:MM` time in `Africa/Cairo`. |
| `days_of_week` | `TEXT` | `NOT NULL DEFAULT '1,2,3,4,5,6,7'` | Canonical sorted CSV of ISO weekdays (`1`=Mon .. `7`=Sun). |
| `is_active` | `INTEGER` | `NOT NULL DEFAULT 1 CHECK (is_active IN (0, 1))` | `1` enabled, `0` disabled. |
| `created_at` | `TEXT` | `NOT NULL` | UTC ISO-8601 creation timestamp. |
| `updated_at` | `TEXT` | `NOT NULL` | UTC ISO-8601 last update timestamp. |

**Index:** `idx_schedules_assignment_active` on `(assignment_id, is_active)`

---

### 5. `dose_logs`

Audit history of every scheduled dose occurrence.

| Column | Type | Constraints | Description |
| :--- | :--- | :--- | :--- |
| `id` | `INTEGER` | `PRIMARY KEY AUTOINCREMENT` | Unique dose log ID. |
| `schedule_id` | `INTEGER` | `NULL`, `FK -> medication_schedules(id) ON DELETE SET NULL` | Originating schedule (preserved as `NULL` if schedule deleted). |
| `box_id` | `INTEGER` | `NOT NULL`, `FK -> boxes(id) ON DELETE RESTRICT` | Physical box ID. |
| `medication_id` | `INTEGER` | `NOT NULL`, `FK -> medications(id) ON DELETE RESTRICT` | Medication ID. |
| `scheduled_at` | `TEXT` | `NOT NULL` | Scheduled occurrence timestamp in UTC ISO-8601. |
| `opened_at` | `TEXT` | `NULL` | Timestamp when ESP32 reported `executed`. |
| `confirmed_at` | `TEXT` | `NULL` | Timestamp when patient confirmed intake via Flutter. |
| `status` | `TEXT` | `NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'opened', 'confirmed', 'missed', 'failed'))` | Dose lifecycle status. |
| `notes` | `TEXT` | `NULL` | Failure reason, miss reason, or patient note. |
| `created_at` | `TEXT` | `NOT NULL` | UTC ISO-8601 creation timestamp. |
| `updated_at` | `TEXT` | `NOT NULL` | UTC ISO-8601 last update timestamp. |

**Unique Constraint:** `UNIQUE (schedule_id, scheduled_at)` prevents duplicate dose logs for the same scheduled occurrence.

**Important Semantic Distinction:**
- `opened` means the embedded device reported that the compartment lock opened (`opened_at` is set). It does **not** prove the patient swallowed the medication.
- `confirmed` means the patient/caregiver explicitly confirmed intake via `POST /api/dose-logs/{id}/confirm` (`confirmed_at` is set).

**Indexes:**
- `idx_dose_logs_scheduled_at` on `(scheduled_at)`
- `idx_dose_logs_status` on `(status)`
- `idx_dose_logs_box_id` on `(box_id)`
- `idx_dose_logs_medication_id` on `(medication_id)`

---

### 6. `device_commands`

Command queue polled by the ESP32.

| Column | Type | Constraints | Description |
| :--- | :--- | :--- | :--- |
| `id` | `INTEGER` | `PRIMARY KEY AUTOINCREMENT` | Unique command ID used for idempotency. |
| `schedule_id` | `INTEGER` | `NULL`, `FK -> medication_schedules(id) ON DELETE SET NULL` | Originating schedule. |
| `dose_log_id` | `INTEGER` | `NULL`, `FK -> dose_logs(id) ON DELETE SET NULL` | Linked dose log. |
| `box_id` | `INTEGER` | `NOT NULL`, `FK -> boxes(id) ON DELETE RESTRICT` | Target box (`1..3`). |
| `command_type` | `TEXT` | `NOT NULL CHECK (command_type IN ('OPEN_BOX'))` | Strictly whitelisted command type. |
| `payload` | `TEXT` | `NOT NULL` | JSON metadata `{"action":"OPEN","led":"GREEN","box_number":2}`. |
| `occurrence_key` | `TEXT` | `NULL UNIQUE` | Unique key `schedule:{schedule_id}:{scheduled_at}` preventing duplicate commands. |
| `status` | `TEXT` | `NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'sent', 'executed', 'failed'))` | Delivery/execution lifecycle. |
| `attempts` | `INTEGER` | `NOT NULL DEFAULT 0 CHECK (attempts >= 0)` | Number of times delivered to device. |
| `created_at` | `TEXT` | `NOT NULL` | UTC ISO-8601 creation timestamp. |
| `sent_at` | `TEXT` | `NULL` | UTC ISO-8601 timestamp of most recent delivery attempt. |
| `executed_at` | `TEXT` | `NULL` | UTC ISO-8601 completion/failure timestamp. |
| `error_message` | `TEXT` | `NULL` | Error reason if `status = 'failed'`. |

**Index:** `idx_commands_status_id` on `(status, id)`

---

### 7. `device_status`

Single-row table (`id = 1`) storing connection telemetry for the sole embedded controller.

| Column | Type | Constraints | Description |
| :--- | :--- | :--- | :--- |
| `id` | `INTEGER` | `PRIMARY KEY CHECK (id = 1)` | Enforces single-device invariant. |
| `is_online` | `INTEGER` | `NOT NULL DEFAULT 0 CHECK (is_online IN (0, 1))` | Last recorded online flag (`1` on heartbeat; dynamically evaluated against `DEVICE_OFFLINE_TIMEOUT_SECONDS` on read). |
| `last_seen_at` | `TEXT` | `NULL` | UTC ISO-8601 timestamp of latest heartbeat. |
| `firmware_version` | `TEXT` | `NULL` | Reported ESP32 firmware version. |
| `uptime_seconds` | `INTEGER` | `NULL CHECK (uptime_seconds IS NULL OR uptime_seconds >= 0)` | ESP32 uptime in seconds. |
| `created_at` | `TEXT` | `NOT NULL` | UTC ISO-8601 creation timestamp. |
| `updated_at` | `TEXT` | `NOT NULL` | UTC ISO-8601 last update timestamp. |
