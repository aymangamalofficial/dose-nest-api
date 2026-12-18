# 10 — AI Handoff Guide

> **MANDATORY:** Future AI coding assistants MUST read this document, [03-API-REFERENCE.md](file:///c:/xampp/htdocs/Dose%20Nest%20API/docs/03-API-REFERENCE.md), and the relevant integration guide ([04-FLUTTER-INTEGRATION.md](file:///c:/xampp/htdocs/Dose%20Nest%20API/docs/04-FLUTTER-INTEGRATION.md) or [05-EMBEDDED-INTEGRATION.md](file:///c:/xampp/htdocs/Dose%20Nest%20API/docs/05-EMBEDDED-INTEGRATION.md)) **before modifying any code**.

---

## 1. Project Purpose
REST backend for an academic **Medicine Box Management System** connecting one Flutter mobile app, one SQLite database, and one ESP32 embedded controller managing **three physical medicine boxes** (`box_number` `1`, `2`, `3`).

## 2. Complete System Architecture
- **Front Controller:** `public/index.php` loads `.env`, builds `config/app.php`, instantiates `DoseNest\App`, dispatches `Request` through `Router`, and emits JSON `Response`.
- **Layers:** `Router` -> `ApiKeyAuth` + `RateLimiter` -> `Controllers` -> `Services` -> `PDO` (SQLite WAL).

## 3. Technology Stack
- PHP 8.1+ Native (no Composer, no Laravel/frameworks).
- SQLite 3 via `PDO` (`pdo_sqlite`).
- Zero third-party PHP packages.

## 4. Database Relationships
Defined in [schema.sql](file:///c:/xampp/htdocs/Dose%20Nest%20API/database/schema.sql):
- `boxes` (3 seeded rows: `id=1,2,3`, `box_number=1,2,3`).
- `medications` <- `medication_assignments` (`box_id`, `medication_id`).
- `medication_assignments` <- `medication_schedules` (`assignment_id`).
- `medication_schedules` + `boxes` + `medications` -> `dose_logs` (`UNIQUE(schedule_id, scheduled_at)`).
- `medication_schedules` + `dose_logs` + `boxes` -> `device_commands` (`UNIQUE(occurrence_key)`).
- `device_status` (single row `id = 1`).

## 5. Existing API Endpoints
- Public: `GET /`, `GET /docs`, `GET /docs/{slug}` (HTML docs portal), `GET /api/health`
- App (`APP_API_KEY`):
  - `GET /api/boxes`, `GET /api/boxes/{id}`
  - `GET|POST /api/medications`, `GET|PUT|DELETE /api/medications/{id}`
  - `GET|POST /api/assignments`, `GET|PUT|DELETE /api/assignments/{id}`
  - `GET|POST /api/schedules`, `GET|PUT|DELETE /api/schedules/{id}`
  - `GET /api/dose-logs`, `GET /api/dose-logs/{id}`, `POST /api/dose-logs/{id}/confirm`
- Device (`DEVICE_API_KEY`):
  - `GET /api/device/commands/next`
  - `POST /api/device/commands/{id}/complete`
  - `POST /api/device/heartbeat`
  - `POST /api/device/boxes/status`

## 6. Authentication Rules
- Header: `X-API-KEY`.
- `ApiKeyAuth` hashes keys with SHA-256 and compares with `hash_equals()`.
- Missing/invalid key -> `401`. Wrong scope (`app` vs `device`) -> `403`.
- **No Firebase Auth, no user accounts, no multi-tenant logic.**

## 7. JSON Response Conventions
- Success: `{"success": true, "message": "...", "data": {...}}`
- Error: `{"success": false, "message": "...", "errors": {...}}` (`errors` omitted if empty).

## 8. Scheduling Behavior
- Schedules store `scheduled_time` (`HH:MM`) and `start_date`/`end_date` (`YYYY-MM-DD`) in `Africa/Cairo`.
- `SchedulingEngine` runs inside `BEGIN IMMEDIATE` when `GET /api/device/commands/next` is polled.
- Due window is `[scheduled_at, scheduled_at + SCHEDULE_GRACE_SECONDS]` (default `300s`).
- Overdue doses past the grace window become `missed` and **never** auto-open.

## 9. Embedded Communication Protocol
- ESP32 polls `GET /api/device/commands/next` every ~5s, acknowledges via `POST /api/device/commands/{id}/complete`, sends `POST /api/device/heartbeat` every 20–30s, and updates `POST /api/device/boxes/status`.
- Firmware MUST deduplicate execution by `command_id`.

## 10. Command Lifecycle
- `pending` -> `sent` (on poll, `attempts++`) -> `executed` or `failed` (on `/complete`, grace expiry, or `COMMAND_MAX_ATTEMPTS` timeout).
- Unacknowledged `sent` commands are re-offered after `COMMAND_RETRY_TIMEOUT_SECONDS` (default `15s`) with the same `command_id`.

## 11. Important Business Rules
1. **Box exclusivity:** One active assignment per box for overlapping dates (`409` on overlap).
2. **Opening != Consumption:** `/complete` with `executed` sets `dose_logs.status = 'opened'`, NEVER `'confirmed'`. Only `POST /api/dose-logs/{id}/confirm` sets `'confirmed'`.
3. **Command whitelist:** Only `OPEN_BOX` (`action: "OPEN"`) is allowed.
4. **All DB timestamps are UTC ISO-8601 (`Y-m-d\TH:i:s\Z`).**

## 12. Known Limitations
- Single device (`id = 1`) and 3 fixed boxes (`1..3`).
- Polling latency (~5s) instead of push WebSockets/MQTT.
- Static API keys cannot identify individual patient accounts.
- Physical lid-close sensor behavior depends on final ESP32 hardware build.

## 13. Current Implementation Status
- **Complete and tested:** Schema, migrator, auth middleware, rate limiter, all 22 REST endpoints, scheduling engine, retry/ACK logic, automated test suite (9 test suites passing), and full documentation (`docs/01`–`docs/10`, `README.md`).

## 14. File and Folder Responsibilities
- `public/index.php` — HTTP entry point
- `config/app.php` — runtime config & SHA-256 key hashing
- `database/schema.sql`, `database/init.php` — schema DDL & CLI initializer
- `src/Auth/ApiKeyAuth.php` — API key & scope guard
- `src/Database/` — `Connection.php`, `Migrator.php`
- `src/Router/Router.php` — routing & global error boundary
- `src/Controllers/` — HTTP parameter extraction & responses
- `src/Services/` — business rules, scheduling engine, device protocol
- `src/Support/` — `Env`, `Request`, `Response`, `Validator`, `Time`, `Logger`, `RateLimiter`
- `tests/` — `TestRunner.php`, `run.php`

## 15. How to Run Locally
```bash
cp .env.example .env
php database/init.php
php -S 0.0.0.0:8000 -t public
```

## 16. How to Test Changes
```bash
php tests/run.php
```

## 17. How to Extend Safely
- Add new endpoints in `src/App.php` with an explicit scope (`ApiKeyAuth::SCOPE_APP` or `SCOPE_DEVICE`).
- Put business rules in `src/Services/`, keep `src/Controllers/` thin.
- Wrap multi-step DB mutations and command state changes in transactions.
- Add tests to `tests/run.php` and update `docs/03-API-REFERENCE.md` + `docs/10-AI-HANDOFF.md`.

## 18. Strict Rules Future AI Agents Must Follow
- **Read this document (`docs/10-AI-HANDOFF.md`) before modifying the project.**
- **Read `docs/03-API-REFERENCE.md` and the relevant integration guide (`04` or `05`) before changing endpoints.**
- **Never invent endpoints or fields in code or documentation.**
- **Never break existing API contracts without documenting the change.**
- **Update documentation whenever implementation changes.**
- **Preserve backward compatibility whenever practical.**
- **Do not introduce unnecessary frameworks, Composer dependencies, or multi-tenant complexity.**
- **Do not assume hardware capabilities (e.g., lid-close sensors, pill-drop IR sensors) that have not been confirmed.**
- **Always verify changes by running `php tests/run.php` and reporting exact observed results.**
