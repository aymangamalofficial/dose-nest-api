# Dose Nest API — Medicine Box Management System

A lightweight, dependency-free **PHP 8.1+ Native REST API** backed by **SQLite (PDO)** for coordinating a Flutter mobile app and an ESP32-controlled 3-box smart medicine dispenser.

---

## Architecture Overview

- **Flutter Mobile App** (`X-API-KEY: APP_API_KEY`): Manages medications, box assignments, `Africa/Cairo` schedules, views box/device status and dose logs, and confirms medication intake. *(Firebase Auth is handled independently inside Flutter.)*
- **PHP Native REST API**: Handles authentication, validation, scheduling evaluation, safe command queuing, and consistent JSON responses.
- **SQLite Database**: Stores boxes, medications, assignments, schedules, dose logs, commands, and device status with foreign keys, WAL mode, and uniqueness guarantees.
- **ESP32 Embedded Board** (`X-API-KEY: DEVICE_API_KEY`): Polls for pending `OPEN_BOX` commands, drives locks/LEDs for Boxes 1–3, reports execution results, sends heartbeats, and syncs box states.

---

## Technology Stack

- PHP 8.1+ Native (tested on PHP 8.2.12, zero external dependencies)
- SQLite 3 + `PDO` (`pdo_sqlite`)
- REST JSON over HTTP / HTTPS
- Git

---

## Key Features

- Auto-initialized SQLite schema with exactly 3 physical boxes (`1`, `2`, `3`) and 1 device status record.
- Dual-key API authentication (`APP_API_KEY` and `DEVICE_API_KEY`) using SHA-256 + `hash_equals()` and strict cross-client `403` isolation.
- `Africa/Cairo` timezone scheduling engine with UTC ISO-8601 storage.
- Duplicate-proof command generation and at-least-once retry delivery (`command_id` idempotency).
- Conservative safety rules: overdue doses are marked `missed` (never auto-opened), and hardware unlock (`opened`) is kept strictly separate from patient intake (`confirmed`).
- Automated integration test suite (`tests/run.php`).

---

## Project Structure

```text
Dose Nest API/
├── config/app.php
├── database/
│   ├── init.php
│   └── schema.sql
├── docs/
│   ├── 01-PROJECT-OVERVIEW.md
│   ├── 02-DATABASE-SCHEMA.md
│   ├── 03-API-REFERENCE.md
│   ├── 04-FLUTTER-INTEGRATION.md
│   ├── 05-EMBEDDED-INTEGRATION.md
│   ├── 06-SCHEDULING-AND-COMMAND-FLOW.md
│   ├── 07-SECURITY.md
│   ├── 08-SETUP-AND-DEPLOYMENT.md
│   ├── 09-TESTING.md
│   └── 10-AI-HANDOFF.md
├── public/
│   ├── .htaccess
│   └── index.php
├── src/
│   ├── App.php
│   ├── bootstrap.php
│   ├── Auth/ApiKeyAuth.php
│   ├── Controllers/
│   ├── Database/
│   ├── Exceptions/ApiException.php
│   ├── Router/Router.php
│   ├── Services/
│   └── Support/
├── storage/logs/
├── tests/
│   ├── TestRunner.php
│   └── run.php
├── .env.example
├── .gitignore
└── README.md
```

---

## Quick Start (Local Development)

1. **Create `.env`:**
   ```bash
   cp .env.example .env
   ```
   Set strong keys for `APP_API_KEY` and `DEVICE_API_KEY` in `.env` (generate with `php -r "echo bin2hex(random_bytes(32));"`).

2. **Initialize the SQLite database:**
   ```bash
   php database/init.php
   ```

3. **Run the automated tests:**
   ```bash
   php tests/run.php
   ```

4. **Start the local server:**
   ```bash
   php -S 0.0.0.0:8000 -t public
   ```

5. **Verify health:**
   ```bash
   curl http://localhost:8000/api/health
   ```

---

## Documentation

| Guide | Description |
| :--- | :--- |
| [01 — Project Overview](docs/01-PROJECT-OVERVIEW.md) | System architecture, components, assumptions, and boundaries |
| [02 — Database Schema](docs/02-DATABASE-SCHEMA.md) | Tables, columns, constraints, indexes, and Mermaid ERD |
| [03 — API Reference](docs/03-API-REFERENCE.md) | Complete endpoint specs, validation rules, responses, and cURL examples |
| [04 — Flutter Integration](docs/04-FLUTTER-INTEGRATION.md) | Dart client, models, CRUD, error/retry handling, UI states |
| [05 — Embedded Integration](docs/05-EMBEDDED-INTEGRATION.md) | ESP32 polling, idempotency, LED/lock rules, pseudocode |
| [06 — Scheduling & Command Flow](docs/06-SCHEDULING-AND-COMMAND-FLOW.md) | Timezone rules, lifecycle state diagrams, sequence diagram |
| [07 — Security](docs/07-SECURITY.md) | API keys, hashing, HTTPS, validation, rate limiting, rotation |
| [08 — Setup & Deployment](docs/08-SETUP-AND-DEPLOYMENT.md) | Local, Apache/XAMPP, production HTTPS, backups, troubleshooting |
| [09 — Testing](docs/09-TESTING.md) | Automated suite, test coverage, manual smoke checks |
| [10 — AI Handoff](docs/10-AI-HANDOFF.md) | Architecture summary and mandatory rules for AI assistants |

---

## Security Notes

- Never commit `.env`, real API keys, or production `*.sqlite` files.
- Always deploy behind **HTTPS** in production.

## Project Status

Core REST API, SQLite schema, authentication, scheduling engine, automated test suite (9/9 passing), and full technical documentation are implemented and verified.
