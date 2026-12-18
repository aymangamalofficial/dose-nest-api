# 07 — Security

## 1. API Key Architecture

Dose Nest API uses scoped API Key authentication with **two separate keys** passed via the `X-API-KEY` HTTP header:

| Key | Client | Permitted Scope |
| :--- | :--- | :--- |
| `APP_API_KEY` | Flutter mobile application | Read boxes; CRUD medications, assignments, schedules; read & confirm dose logs. |
| `DEVICE_API_KEY` | ESP32 embedded board | Poll commands, acknowledge command execution, send heartbeats, report box status. |

- **Missing or unrecognized key:** HTTP `401 Unauthorized`.
- **Valid key calling another client's route:** HTTP `403 Forbidden` (e.g., `DEVICE_API_KEY` calling `/api/medications` or `APP_API_KEY` calling `/api/device/heartbeat`).
- **Implementation:** [ApiKeyAuth.php](file:///c:/xampp/htdocs/Dose%20Nest%20API/src/Auth/ApiKeyAuth.php).

---

## 2. Key Generation & Storage

Generate cryptographically random 256-bit keys:
```bash
php -r "echo bin2hex(random_bytes(32)) . PHP_EOL;"
```

Compute SHA-256 digests for production storage (`*_HASH` in `.env` or web server environment variables):
```bash
php -r "echo hash('sha256', 'YOUR_RAW_KEY') . PHP_EOL;"
```

- `config/app.php` hashes plain keys immediately on startup and stores only lowercase SHA-256 digests in runtime configuration.
- `ApiKeyAuth::authenticate()` hashes the incoming `X-API-KEY` with SHA-256 and compares both digests using constant-time `hash_equals()`.
- `.env` is excluded in `.gitignore`. Never commit real keys or `.env` to Git.
- `Logger.php` automatically redacts any context key containing `key`, `secret`, or `token`, and `ApiKeyAuth` never logs key values.

---

## 3. Transport Security (HTTPS)

- Local development may use HTTP over localhost/LAN.
- **Production deployments MUST enforce HTTPS (TLS 1.2+)** via reverse proxy (Nginx/Apache/Cloudflare) with HSTS enabled, because `X-API-KEY` is transmitted on every request.

---

## 4. Input Validation & SQL Injection Prevention

- Every endpoint validates input strictly via [Validator.php](file:///c:/xampp/htdocs/Dose%20Nest%20API/src/Support/Validator.php) (type checks, length limits, enum whitelists, calendar date checks, 24-hour time regex, ISO-8601 parsing).
- Malformed JSON returns `400 Bad Request`.
- Every database query uses **PDO prepared statements** (`PDO::ATTR_EMULATE_PREPARES => false`) plus SQLite `CHECK` constraints (`box_number IN (1, 2, 3)`, `command_type IN ('OPEN_BOX')`, status enums).
- Arbitrary payloads cannot trigger unwhitelisted hardware actions.

---

## 5. Rate Limiting

[RateLimiter.php](file:///c:/xampp/htdocs/Dose%20Nest%20API/src/Support/RateLimiter.php) provides a lightweight file-backed fixed-window limiter keyed by `scope + clientIp`, configurable via:
```ini
RATE_LIMIT_MAX_REQUESTS=120
RATE_LIMIT_WINDOW_SECONDS=60
```
Setting `RATE_LIMIT_MAX_REQUESTS=0` disables rate limiting. Exceeding the limit returns HTTP `429 Too Many Requests`.

---

## 6. Security Limitations of Embedded & Mobile API Keys

Because this is an academic single-device system without per-user OAuth/JWT tokens:
1. **Flutter APK/IPA extraction:** Any API key compiled into a mobile binary via `--dart-define` can theoretically be extracted by a determined attacker with device access. Mitigate by restricting network exposure in academic demos, using HTTPS, and rotating keys if exposed.
2. **ESP32 Flash storage:** Plain `DEVICE_API_KEY` in unencrypted ESP32 flash can be read via physical UART/flash dump unless ESP32 Flash Encryption is enabled.
3. **No per-user authorization:** `APP_API_KEY` grants full access to the single device's medications and schedules.

---

## 7. Key Rotation Procedure

1. Generate a new key (`php -r "echo bin2hex(random_bytes(32));"`).
2. Compute its SHA-256 digest (`APP_API_KEY_HASH` or `DEVICE_API_KEY_HASH`).
3. Update `.env` on the server (removing the old key/hash).
4. Re-build/re-flash the Flutter app (`--dart-define`) or ESP32 firmware with the new key.
5. Verify `401` with the old key and `200` with the new key.
