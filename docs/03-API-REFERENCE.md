# 03 — API Reference

All endpoints return JSON with `Content-Type: application/json; charset=utf-8`.

## Response Envelope

**Success:**
```json
{
  "success": true,
  "message": "Operation completed successfully",
  "data": {}
}
```

**Error:**
```json
{
  "success": false,
  "message": "Validation failed",
  "errors": {
    "field_name": ["Error detail"]
  }
}
```
(`errors` is omitted when there are no field-level errors, e.g., `401`, `403`, `404`, `405`, `409`, `429`, `500`.)

## Authentication Scopes

- **Public:** No `X-API-KEY` header required (`GET /api/health`).
- **App (`APP_API_KEY`):** Requires `X-API-KEY: <APP_API_KEY>`.
- **Device (`DEVICE_API_KEY`):** Requires `X-API-KEY: <DEVICE_API_KEY>`.

Missing/invalid keys return `401 Unauthorized`. Valid keys calling an endpoint outside their scope return `403 Forbidden`.

---

## Public Web Documentation & Health Endpoints

### `GET /`, `GET /docs`, `GET /docs/{slug}`
- **Purpose:** Serves the live HTML documentation portal (`README.md` and `docs/*.md`, including Mermaid diagrams).
- **Auth:** Public (no API key required).
- **Path Parameters:** `slug` (e.g. `01-PROJECT-OVERVIEW`, `02-DATABASE-SCHEMA`, `03-API-REFERENCE`, ..., `10-AI-HANDOFF`).
- **Success (`200`):** `text/html; charset=utf-8` rendered documentation page.
- **Errors:** `404` JSON if `slug` is not in the documentation whitelist.

### `GET /api/health`
- **Purpose:** Verify API availability and configured timezone.
- **Auth:** Public (no API key required).
- **Success (`200`):**
```json
{
  "success": true,
  "message": "Service is healthy",
  "data": {
    "status": "ok",
    "timezone": "Africa/Cairo",
    "timestamp": "2026-12-18T12:00:00Z"
  }
}
```
- **cURL:**
```bash
curl -s http://localhost:8000/api/health
```

---

## Flutter App Endpoints (`APP_API_KEY`)

### 1. Boxes

#### `GET /api/boxes`
- **Purpose:** Retrieve all three physical boxes (`1`, `2`, `3`), their active medication assignments, and current device status.
- **Auth:** `APP_API_KEY` (`X-API-KEY`)
- **Success (`200`):**
```json
{
  "success": true,
  "message": "Boxes retrieved successfully",
  "data": {
    "boxes": [
      {
        "id": 1,
        "box_number": 1,
        "status": "idle",
        "led_status": "OFF",
        "lock_status": "LOCKED",
        "active_assignment": {
          "id": 1,
          "medication_id": 1,
          "medication_name": "Metformin",
          "medication_dosage": "500mg",
          "quantity": 14,
          "start_date": "2026-12-18",
          "end_date": "2026-12-31"
        },
        "created_at": "2026-12-18T03:00:00Z",
        "updated_at": "2026-12-18T03:00:00Z"
      }
    ],
    "device_status": {
      "is_online": true,
      "last_seen_at": "2026-12-18T11:59:50Z",
      "firmware_version": "1.0.0",
      "uptime_seconds": 3600,
      "updated_at": "2026-12-18T11:59:50Z"
    }
  }
}
```
- **Errors:** `401`, `403`, `429`
- **cURL:**
```bash
curl -s -H "X-API-KEY: $APP_API_KEY" http://localhost:8000/api/boxes
```

#### `GET /api/boxes/{id}`
- **Purpose:** Retrieve details for one box (`1`, `2`, or `3`).
- **Auth:** `APP_API_KEY`
- **Path Parameters:** `id` (positive integer `1..3`)
- **Success (`200`):** Returns box object with `active_assignment` and `device_status`.
- **Errors:** `400` (non-integer ID), `401`, `403`, `404` (ID not found), `429`
- **cURL:**
```bash
curl -s -H "X-API-KEY: $APP_API_KEY" http://localhost:8000/api/boxes/2
```

---

### 2. Medications

#### `GET /api/medications`
- **Purpose:** List all medications ordered newest-first.
- **Auth:** `APP_API_KEY`
- **Success (`200`):** `data.medications` array.
- **cURL:**
```bash
curl -s -H "X-API-KEY: $APP_API_KEY" http://localhost:8000/api/medications
```

#### `POST /api/medications`
- **Purpose:** Create a new medication.
- **Auth:** `APP_API_KEY`
- **Headers:** `X-API-KEY`, `Content-Type: application/json`
- **Request Body:**
```json
{
  "name": "Metformin",
  "dosage": "500mg",
  "description": "Take after breakfast"
}
```
- **Validation Rules:**
  - `name`: required non-empty string, max 150 chars.
  - `dosage`: required non-empty string, max 100 chars.
  - `description`: optional nullable string, max 1000 chars.
- **Success (`201`):** Returns created medication in `data`.
- **Errors:** `400` (malformed JSON), `401`, `403`, `422` (validation), `429`
- **cURL:**
```bash
curl -s -X POST -H "X-API-KEY: $APP_API_KEY" -H "Content-Type: application/json" \
  -d '{"name":"Metformin","dosage":"500mg","description":"Take after breakfast"}' \
  http://localhost:8000/api/medications
```

#### `GET /api/medications/{id}`
- **Purpose:** Get a single medication by ID.
- **Auth:** `APP_API_KEY`
- **Errors:** `400`, `401`, `403`, `404`, `429`

#### `PUT /api/medications/{id}`
- **Purpose:** Update an existing medication.
- **Auth:** `APP_API_KEY`
- **Request Body & Validation:** Same as `POST /api/medications`.
- **Success (`200`):** Updated medication in `data`.
- **Errors:** `400`, `401`, `403`, `404`, `422`, `429`

#### `DELETE /api/medications/{id}`
- **Purpose:** Delete a medication.
- **Auth:** `APP_API_KEY`
- **Side Effects / Guards:** Rejected with `409 Conflict` if referenced by any `medication_assignments` or `dose_logs` row.
- **Success (`200`):** `data: []`
- **Errors:** `400`, `401`, `403`, `404`, `409`, `429`

---

### 3. Medication Assignments

#### `GET /api/assignments`
- **Purpose:** List medication-to-box assignments.
- **Auth:** `APP_API_KEY`
- **Query Parameters (all optional):**
  - `box_id` (`1..3`)
  - `medication_id` (positive integer)
  - `is_active` (`true`/`false` or `1`/`0`)
- **Success (`200`):** `data.assignments` array with `medication_name`, `medication_dosage`, and `box_number`.
- **Errors:** `401`, `403`, `422` (invalid query param), `429`

#### `POST /api/assignments`
- **Purpose:** Assign a medication to one of the three physical boxes.
- **Auth:** `APP_API_KEY`
- **Request Body:**
```json
{
  "medication_id": 1,
  "box_id": 2,
  "quantity": 14,
  "start_date": "2026-12-18",
  "end_date": "2026-12-31",
  "is_active": true
}
```
- **Validation Rules:**
  - `medication_id`: required integer >= 1, must exist in `medications`.
  - `box_id`: required integer `1..3`, must exist in `boxes`.
  - `quantity`: optional integer `0..10000` (default `1`).
  - `start_date`: required `YYYY-MM-DD` calendar date (`Africa/Cairo`).
  - `end_date`: optional nullable `YYYY-MM-DD`; if provided, must be `>= start_date`.
  - `is_active`: optional boolean (default `true`).
  - **Conflict Rule:** If `is_active` is `true`, no other active assignment on the same `box_id` may have an overlapping `[start_date, end_date]` range (`409 Conflict`).
- **Success (`201`):** Created assignment in `data`.
- **Errors:** `400`, `401`, `403`, `409`, `422`, `429`

#### `GET /api/assignments/{id}`
- **Purpose:** Retrieve one assignment.
- **Auth:** `APP_API_KEY`
- **Errors:** `400`, `401`, `403`, `404`, `429`

#### `PUT /api/assignments/{id}`
- **Purpose:** Update an assignment (same validation and overlap checks as `POST`, excluding itself).
- **Auth:** `APP_API_KEY`
- **Errors:** `400`, `401`, `403`, `404`, `409`, `422`, `429`

#### `DELETE /api/assignments/{id}`
- **Purpose:** Delete an assignment and cascade-delete its schedules.
- **Auth:** `APP_API_KEY`
- **Side Effects:** Any `pending` un-sent `device_commands` belonging to its schedules are marked `failed` (`Parent assignment was deleted`). Historical `dose_logs` are preserved with `schedule_id = NULL`.
- **Errors:** `400`, `401`, `403`, `404`, `429`

---

### 4. Schedules

#### `GET /api/schedules`
- **Purpose:** List medication schedules ordered by `scheduled_time ASC, id ASC`.
- **Auth:** `APP_API_KEY`
- **Query Parameters (optional):**
  - `assignment_id` (positive integer)
  - `is_active` (`true`/`false` or `1`/`0`)
- **Success (`200`):** `data.schedules` array. `days_of_week` is returned as an integer array (e.g. `[1, 3, 5]`, where `1`=Monday .. `7`=Sunday).

#### `POST /api/schedules`
- **Purpose:** Create a schedule for an assignment.
- **Auth:** `APP_API_KEY`
- **Request Body:**
```json
{
  "assignment_id": 1,
  "scheduled_time": "14:00",
  "days_of_week": [1, 3, 5],
  "is_active": true
}
```
- **Validation Rules:**
  - `assignment_id`: required integer >= 1, must exist in `medication_assignments`.
  - `scheduled_time`: required 24-hour time `HH:MM` (or `HH:MM:SS`, normalized to `HH:MM`) in `Africa/Cairo`.
  - `days_of_week`: optional; array of `1..7` or weekday names (`MON`..`SUN`), or comma-separated string (default all 7 days `[1,2,3,4,5,6,7]`).
  - `is_active`: optional boolean (default `true`).
  - **Conflict Rule:** Two active schedules on the same `assignment_id` cannot share the same `scheduled_time` and any overlapping weekday (`409 Conflict`).
- **Success (`201`):** Created schedule in `data`.
- **Errors:** `400`, `401`, `403`, `409`, `422`, `429`

#### `GET /api/schedules/{id}`
- **Purpose:** Retrieve one schedule.
- **Auth:** `APP_API_KEY`

#### `PUT /api/schedules/{id}`
- **Purpose:** Update a schedule.
- **Auth:** `APP_API_KEY`

#### `DELETE /api/schedules/{id}`
- **Purpose:** Delete a schedule. Marks any `pending` un-sent commands for that schedule as `failed`.
- **Auth:** `APP_API_KEY`

---

### 5. Dose Logs

#### `GET /api/dose-logs`
- **Purpose:** List paginated dose logs with optional filters.
- **Auth:** `APP_API_KEY`
- **Query Parameters (all optional):**
  - `date`: `YYYY-MM-DD` (calendar date in `Africa/Cairo`, converted to UTC bounds on `scheduled_at`)
  - `status`: `pending`, `opened`, `confirmed`, `missed`, `failed`
  - `box_id`: `1..3`
  - `medication_id`: positive integer
  - `page`: integer >= 1 (default `1`)
  - `per_page`: integer `1..100` (default `20`)
- **Success (`200`):**
```json
{
  "success": true,
  "message": "Dose logs retrieved successfully",
  "data": {
    "dose_logs": [
      {
        "id": 1,
        "schedule_id": 1,
        "box_id": 2,
        "box_number": 2,
        "medication_id": 1,
        "medication_name": "Aspirin",
        "medication_dosage": "100mg",
        "scheduled_at": "2026-12-18T12:00:00Z",
        "opened_at": "2026-12-18T12:00:30Z",
        "confirmed_at": null,
        "status": "opened",
        "notes": null,
        "created_at": "2026-12-18T12:00:05Z",
        "updated_at": "2026-12-18T12:00:30Z"
      }
    ],
    "pagination": {
      "page": 1,
      "per_page": 20,
      "total": 1,
      "total_pages": 1
    }
  }
}
```
- **Errors:** `401`, `403`, `422` (invalid filter/pagination), `429`

#### `GET /api/dose-logs/{id}`
- **Purpose:** Retrieve one dose log by ID.
- **Auth:** `APP_API_KEY`
- **Errors:** `400`, `401`, `403`, `404`, `429`

#### `POST /api/dose-logs/{id}/confirm`
- **Purpose:** Explicitly confirm that the patient took the medication (transitions `opened` or `pending` -> `confirmed`).
- **Auth:** `APP_API_KEY`
- **Request Body (optional):**
```json
{
  "notes": "Taken with water"
}
```
- **Success (`200`):** Updated dose log with `status: "confirmed"` and `confirmed_at` set. Idempotent if already `confirmed`.
- **Errors:** `400`, `401`, `403`, `404`, `409` (if status is `missed` or `failed`), `422`, `429`

---

## Embedded Device Endpoints (`DEVICE_API_KEY`)

### `GET /api/device/commands/next`
- **Purpose:** Evaluates due schedules (`Africa/Cairo`), expires missed schedules, and returns either a retryable unacknowledged `sent` command (past `COMMAND_RETRY_TIMEOUT_SECONDS`) or the oldest `pending` command, marking it `sent`.
- **Auth:** `DEVICE_API_KEY`
- **Success (`200` — Command available):**
```json
{
  "success": true,
  "message": "Pending command retrieved",
  "data": {
    "command_id": 15,
    "box_id": 2,
    "box_number": 2,
    "action": "OPEN",
    "led": "GREEN",
    "attempts": 1,
    "created_at": "2026-12-18T12:00:05Z"
  }
}
```
- **Success (`200` — No command available):**
```json
{
  "success": true,
  "message": "No pending commands available",
  "data": {
    "command": null
  }
}
```
- **Side Effects:** Runs `SchedulingEngine::evaluateInTransaction()` inside `BEGIN IMMEDIATE`, inserts `dose_logs` (`pending`/`missed`) and `device_commands` (`pending`), updates returned command `status = 'sent'`, `sent_at`, `attempts = attempts + 1`.
- **cURL:**
```bash
curl -s -H "X-API-KEY: $DEVICE_API_KEY" http://localhost:8000/api/device/commands/next
```

### `POST /api/device/commands/{id}/complete`
- **Purpose:** Report command execution success or failure from the embedded board.
- **Auth:** `DEVICE_API_KEY`
- **Request Body (Success):**
```json
{
  "status": "executed",
  "box_id": 2,
  "executed_at": "2026-12-18T14:00:05+02:00"
}
```
- **Request Body (Failure):**
```json
{
  "status": "failed",
  "error_message": "Unable to unlock box"
}
```
- **Validation Rules:**
  - `status`: required, `"executed"` or `"failed"`.
  - `box_id`: optional integer `1..3`; if supplied, must match the command's `box_id`.
  - `executed_at`: optional ISO-8601 datetime string (parsed to UTC; defaults to current UTC time).
  - `error_message`: optional nullable string (max 500 chars).
- **Side Effects:**
  - On `executed`: command `status='executed'`; linked `dose_logs` becomes `status='opened'` (NEVER `confirmed`); box becomes `status='open'`, `led_status='GREEN'`, `lock_status='UNLOCKED'`.
  - On `failed`: command `status='failed'`; linked `dose_logs` becomes `status='failed'`; box becomes `status='error'`, `led_status='RED'`, `lock_status='ERROR'`.
  - Idempotent if the same terminal `status` is re-submitted; returns `409 Conflict` if attempting to flip between `executed` and `failed`.
- **Success (`200`):**
```json
{
  "success": true,
  "message": "Command execution status recorded",
  "data": {
    "command_id": 15,
    "box_id": 2,
    "dose_log_id": 8,
    "status": "executed",
    "executed_at": "2026-12-18T12:00:05Z",
    "error_message": null
  }
}
```

### `POST /api/device/heartbeat`
- **Purpose:** Record device liveness, firmware version, and uptime.
- **Auth:** `DEVICE_API_KEY`
- **Request Body:**
```json
{
  "firmware_version": "1.0.0",
  "uptime_seconds": 3600
}
```
- **Validation Rules:**
  - `firmware_version`: optional nullable string, max 64 chars.
  - `uptime_seconds`: optional nullable integer >= 0.
- **Success (`200`):** Returns updated `device_status` object (`is_online: true`, `last_seen_at`, etc.).

### `POST /api/device/boxes/status`
- **Purpose:** Report current LED and lock states of physical boxes (1–3).
- **Auth:** `DEVICE_API_KEY`
- **Request Body:**
```json
{
  "boxes": [
    { "box_number": 1, "led_status": "OFF", "lock_status": "LOCKED" },
    { "box_number": 2, "led_status": "GREEN", "lock_status": "UNLOCKED" },
    { "box_number": 3, "led_status": "OFF", "lock_status": "LOCKED" }
  ]
}
```
- **Validation Rules:**
  - `boxes`: required non-empty array (1–3 items), no duplicate `box_number`.
  - `box_number`: required integer `1..3`.
  - `led_status`: required enum `OFF`, `GREEN`, `RED`, `YELLOW`, `BLUE`.
  - `lock_status`: required enum `LOCKED`, `UNLOCKED`, `UNKNOWN`, `ERROR`.
- **Side Effects:** Updates `boxes.led_status`, `boxes.lock_status`, and derives `boxes.status` (`ERROR`->`error`, `UNLOCKED`->`open`, otherwise `idle`).
- **Success (`200`):** Returns updated `boxes` array.
