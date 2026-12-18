# 01 — Project Overview

## 1. Project Purpose

**Dose Nest API** is the backend REST service for an academic **Medicine Box Management System**. It coordinates medication schedules configured by a Flutter mobile application with a physical Wi-Fi-enabled embedded controller (ESP32) that drives **three physical medicine boxes** (`box_number` 1, 2, and 3).

The backend acts as the single source of truth for:

- Physical box states and LED/lock telemetry.
- Medication catalog records.
- Medication-to-box assignments.
- Timezone-aware (`Africa/Cairo`) medication schedules.
- Safe, idempotent command dispatch to the embedded board.
- Auditable medication dose logs separating **physical box opening** (`opened`) from **patient intake confirmation** (`confirmed`).

---

## 2. System Architecture

```mermaid
flowchart LR
    Flutter["Flutter Mobile App\n(User UI + Firebase Auth)"]
    API["Dose Nest PHP Native REST API\n(public/index.php -> Router -> Services)"]
    SQLite[("SQLite Database\ndatabase/dose_nest.sqlite")]
    ESP32["ESP32 Embedded Board\n(Wi-Fi HTTP Polling)"]
    Boxes["3 Physical Medicine Boxes\n(Locks + Status LEDs)"]

    Flutter -- "HTTPS + X-API-KEY: APP_API_KEY" --> API
    API -- "PDO SQLite (WAL + Transactions)" --> SQLite
    ESP32 -- "HTTPS + X-API-KEY: DEVICE_API_KEY" --> API
    ESP32 -- "GPIO / Solenoid / LED Control" --> Boxes
```

---

## 3. System Components & Responsibilities

| Component | Technology | Responsibilities |
| :--- | :--- | :--- |
| **Mobile Application** | Flutter (Dart) | Patient/caregiver UI, optional Firebase Authentication (external to this API), managing medications, assigning medicines to boxes 1–3, configuring schedules, viewing box status and dose logs, and explicitly confirming medication intake. |
| **REST API Backend** | PHP 8.1+ Native (no framework) | Request routing, API key authentication & scope enforcement, input validation, business rules, `Africa/Cairo` schedule evaluation, command queue management, and JSON response formatting. |
| **Database** | SQLite 3 via PDO (`pdo_sqlite`) | Persistent relational storage with foreign-key enforcement, WAL concurrency mode, and unique constraints preventing duplicate commands or duplicate dose logs. |
| **Embedded Controller** | ESP32 (or compatible Wi-Fi MCU) | Periodically polls `/api/device/commands/next`, actuates box locks and indicator LEDs conservatively, reports command execution results, sends heartbeats, and reports physical box LED/lock states. |
| **Physical Hardware** | 3 Medicine Compartments | Individual compartments numbered `1`, `2`, and `3`, each with an actuator/lock mechanism and indicator LED. |

---

## 4. Technology Stack

- **Language:** PHP 8.1+ (tested on PHP 8.2.12), strict types (`declare(strict_types=1)`), zero external Composer/framework dependencies.
- **Database:** SQLite 3 via PHP `PDO` (`pdo_sqlite`), `PRAGMA foreign_keys = ON`, `PRAGMA journal_mode = WAL`, `PRAGMA busy_timeout = 5000`.
- **Protocol:** JSON over HTTP (local development) and HTTPS (production).
- **Version Control:** Git.

---

## 5. Architecture Layers in Codebase

1. **Configuration (`config/app.php`, `src/Support/Env.php`):** Parses `.env` without overriding process env vars and computes SHA-256 hashes of API keys in memory.
2. **Database Connection & Migration (`src/Database/Connection.php`, `src/Database/Migrator.php`, `database/schema.sql`, `database/init.php`):** Configures PDO SQLite and idempotently seeds the 3 boxes and 1 `device_status` row.
3. **HTTP & Routing (`src/Support/Request.php`, `src/Support/Response.php`, `src/Router/Router.php`, `public/index.php`):** Parses requests, matches routes, enforces auth/rate limits, and handles exceptions consistently.
4. **Authentication (`src/Auth/ApiKeyAuth.php`):** Validates `X-API-KEY` via `hash_equals()` and enforces `app` vs `device` endpoint isolation.
5. **Validation & Time (`src/Support/Validator.php`, `src/Support/Time.php`):** Validates payloads, normalizes weekdays/dates/times, stores UTC ISO-8601 timestamps, and evaluates schedules in `Africa/Cairo`.
6. **Domain Services (`src/Services/*.php`):** Encapsulates business logic for boxes, medications, assignments, schedules, dose logs, scheduling engine, and embedded device communication.
7. **Controllers (`src/Controllers/*.php`):** Thin adapters mapping HTTP parameters and JSON bodies to service calls.

---

## 6. Current Assumptions & System Limitations

1. **Single Physical Device & Fixed 3 Boxes:** Exactly one embedded controller (`device_status.id = 1`) and three boxes (`box_number` `1`, `2`, `3`) exist. Multi-device and multi-tenant features are out of scope.
2. **No User Accounts / No Firebase Inside API:** Authentication inside this API is strictly via `APP_API_KEY` and `DEVICE_API_KEY`. Any Firebase Authentication in Flutter is completely independent of this API.
3. **One Active Medication per Box:** `AssignmentService` enforces that a single box cannot have two overlapping active assignments at the same time. The relational `medication_assignments` table allows relaxing this check later if physical dividers are added.
4. **Polling Architecture:** The ESP32 polls over HTTP/HTTPS (`GET /api/device/commands/next`) rather than maintaining persistent WebSocket/MQTT connections. Command latency equals the polling interval (recommended: 5 seconds).
5. **Overdue Doses Are Never Auto-Opened:** If a scheduled dose passes its configurable grace window (`SCHEDULE_GRACE_SECONDS`, default `300` seconds) without execution, it is marked `missed` and never queued for automatic unlocking.
6. **Opening != Consumption:** A successful `OPEN_BOX` execution sets `dose_logs.status = 'opened'`. Only an explicit mobile app action (`POST /api/dose-logs/{id}/confirm`) sets `status = 'confirmed'`.
7. **Hardware Confirmation Boundaries:** Exact physical sensor wiring (e.g., whether the ESP32 has a magnetic reed switch to detect physical lid closure or only solenoid pulse actuation) is isolated behind the `POST /api/device/boxes/status` and `POST /api/device/commands/{id}/complete` contracts and should be confirmed against the final hardware build.
