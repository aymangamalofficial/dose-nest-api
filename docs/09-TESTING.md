# 09 — Testing Guide

## 1. Running the Automated Test Suite

The project includes a zero-dependency PHP integration and unit test suite in [tests/run.php](file:///c:/xampp/htdocs/Dose%20Nest%20API/tests/run.php) and [tests/TestRunner.php](file:///c:/xampp/htdocs/Dose%20Nest%20API/tests/TestRunner.php).

Each test creates an isolated temporary SQLite database file in the system temp directory, exercises the full [App](file:///c:/xampp/htdocs/Dose%20Nest%20API/src/App.php) router/auth/controller/service/database stack, and uses `Time::setTestNow()` for deterministic `Africa/Cairo` scheduling tests without affecting `database/dose_nest.sqlite`.

Run all tests:
```bash
php tests/run.php
```

### Expected Output
```text
[PASS] Database initializes schema, 3 boxes, and 1 device_status row idempotently
[PASS] Authentication rejects missing/invalid keys (401) and cross-client access (403)
[PASS] Medications CRUD, validation errors, and conflict protection
[PASS] Assignments and Schedules enforce box constraints, date/time validation, and overlap conflicts
[PASS] Scheduling engine generates command once, supports safe retry, and separates opened from confirmed
[PASS] Overdue schedules mark missed without auto-opening and failed commands update dose logs
[PASS] Device heartbeat, box status validation, and dose log filtering/pagination work
[PASS] Malformed JSON (400), 404/405 routing, and rate limiting (429)
[PASS] Command retry exhaustion marks command failed and assignment/schedule updates & deletes work

----------------------------------------
Tests run: 9, Passed: 9, Failed: 0
```

---

## 2. What Each Test Covers

1. **Database Initialization:** Verifies all 7 tables are created, Boxes `1`, `2`, `3` and `device_status` row `1` are seeded, and re-running `Migrator::migrate()` is idempotent.
2. **Authentication & Cross-Client Restrictions:** Verifies public `/api/health` (`200`), missing key (`401`), invalid key (`401`), `DEVICE_API_KEY` blocked on app endpoints (`403`), and `APP_API_KEY` blocked on device endpoints (`403`).
3. **Medications CRUD:** Verifies `422` validation errors, `201` creation, `200` retrieval/update/delete, and `404` after deletion.
4. **Assignments & Schedules Validation:** Verifies invalid `box_id` (`422`), `end_date < start_date` (`422`), overlapping active assignment on same box (`409`), medication delete protection (`409`), invalid time/weekday (`422`), weekday normalization (`['FRI','MON']` -> `[1,5]`), and overlapping schedule conflict (`409`).
5. **Scheduling & Command Delivery Lifecycle:** Verifies inactive schedules, wrong weekdays, pre-due polling (`command: null`), exact due-window command generation (`OPEN`, `GREEN`), repeated polling duplicate prevention, retry delivery after 15s with same `command_id` (`attempts: 2`), idempotent `/complete`, conflicting ACK (`409`), `opened` vs `confirmed` separation, and `POST /api/dose-logs/{id}/confirm`.
6. **Missed & Failed Doses:** Verifies overdue schedules past `300s` mark `missed` without creating `OPEN_BOX`, and device `status: "failed"` sets command/dose_log `failed` and box `error`/`RED`.
7. **Device Heartbeat, Box Status & Dose Log Filters:** Verifies heartbeat online state, offline timeout derivation (`> 60s`), box status enum validation, and `date`/`box_id`/`page`/`per_page` dose log filtering.
8. **HTTP Error Handling & Rate Limiting:** Verifies malformed JSON (`400`), `405 Method Not Allowed`, `404 Not Found`, and `429 Too Many Requests`.
9. **Retry Exhaustion & Cascade Cleanup:** Verifies commands fail after `COMMAND_MAX_ATTEMPTS` timeouts, and updates/deletes on schedules and assignments clean up pending commands safely.

---

## 3. Manual HTTP Smoke Test (cURL)

With `php -S localhost:8000 -t public` running:
```bash
# 1. Health check
curl -s http://localhost:8000/api/health

# 2. Unauthorized check (expect 401)
curl -i -s http://localhost:8000/api/boxes

# 3. List boxes (expect 200 and 3 boxes)
curl -s -H "X-API-KEY: change-me-flutter-app-api-key" http://localhost:8000/api/boxes

# 4. Device heartbeat (expect 200)
curl -s -X POST -H "X-API-KEY: change-me-esp32-device-api-key" \
  -H "Content-Type: application/json" \
  -d '{"firmware_version":"1.0.0","uptime_seconds":120}' \
  http://localhost:8000/api/device/heartbeat
```
