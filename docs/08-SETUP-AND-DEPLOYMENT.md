# 08 — Setup and Deployment

## 1. Requirements

- **PHP:** 8.1 or newer (verified with PHP 8.2.12).
- **Required PHP Extensions:**
  - `PDO`
  - `pdo_sqlite`
  - `json`
  - `mbstring`
  - `hash`
  - `openssl` (recommended for HTTPS / `random_bytes`)
- **Web Server:** PHP built-in server (local dev), Apache (`mod_rewrite` enabled, e.g., XAMPP), or Nginx + PHP-FPM (production).

Verify extensions:
```bash
php -v
php -m
```

---

## 2. Local Setup

1. **Clone or open the repository:**
   ```bash
   cd "c:\xampp\htdocs\Dose Nest API"
   ```
2. **Create `.env` from `.env.example`:**
   ```bash
   cp .env.example .env
   ```
   Generate secure keys and set `APP_API_KEY` and `DEVICE_API_KEY` in `.env`:
   ```bash
   php -r "echo bin2hex(random_bytes(32)) . PHP_EOL;"
   ```
3. **Initialize the SQLite database:**
   ```bash
   php database/init.php
   ```
   This creates `database/dose_nest.sqlite`, applies [schema.sql](file:///c:/xampp/htdocs/Dose%20Nest%20API/database/schema.sql), and seeds Boxes `1`, `2`, `3` and `device_status` row `1`.
4. **Run the API locally (PHP built-in server):**
   ```bash
   php -S 0.0.0.0:8000 -t public
   ```
   Test health check:
   ```bash
   curl http://localhost:8000/api/health
   ```

---

## 3. Apache (XAMPP) Setup

The repository includes both root [`.htaccess`](file:///c:/xampp/htdocs/Dose%20Nest%20API/.htaccess) and [`public/.htaccess`](file:///c:/xampp/htdocs/Dose%20Nest%20API/public/.htaccess) with:
- `RewriteCond %{HTTP:X-API-KEY} .` -> preserves `X-API-KEY` header under Apache/CGI.
- Front controller rewrite to `public/index.php`.

Recommended Apache VirtualHost configuration (pointing `DocumentRoot` directly to `public/`):
```apache
<VirtualHost *:80>
    ServerName dosenest.local
    DocumentRoot "C:/xampp/htdocs/Dose Nest API/public"
    <Directory "C:/xampp/htdocs/Dose Nest API/public">
        AllowOverride All
        Require all granted
    </Directory>
</VirtualHost>
```

---

## 4. Production Deployment & HTTPS

1. Point the web server `DocumentRoot` strictly to `public/` so `.env`, `database/`, `config/`, `src/`, and `storage/` are never web-accessible.
2. Terminate **HTTPS (TLS 1.2+)** via Nginx/Apache/Let's Encrypt (`certbot`).
3. Set `APP_ENV=production` and `APP_DEBUG=false` in `.env`.
4. Prefer `APP_API_KEY_HASH` and `DEVICE_API_KEY_HASH` (SHA-256 digests) instead of plaintext keys in `.env`.

---

## 5. Database Permissions, Backup & Restore

- **Permissions:** On Linux, ensure the PHP-FPM/Apache user (e.g. `www-data`) owns `database/` and `storage/` with `0750` on directories and `0640` on `dose_nest.sqlite` (WAL mode creates `-wal` and `-shm` sibling files in `database/`, so the directory itself must be writable by the PHP process).
- **Safe Online Backup (SQLite WAL):**
  ```bash
  sqlite3 database/dose_nest.sqlite ".backup 'backups/dose_nest_$(date +%F).sqlite'"
  ```
- **Restore:** Stop PHP/web requests briefly, replace `database/dose_nest.sqlite` (and remove stale `-wal`/`-shm` files if restoring from a clean backup), then start the server.

---

## 6. Troubleshooting

| Symptom | Cause & Fix |
| :--- | :--- |
| `401 Unauthorized` even with valid key in Apache | Ensure `mod_rewrite` is enabled and `AllowOverride All` is set so `HTTP_X_API_KEY` is passed to PHP. |
| `500 Server API key configuration is incomplete` | `.env` is missing or `APP_API_KEY`/`DEVICE_API_KEY` (or `*_HASH`) are empty. |
| `SQLSTATE[HY000]: attempt to write a readonly database` | Web server user lacks write permission on `database/` directory (needed for SQLite journal/WAL files). |
| Schedules fire 2 hours early/late | Verify `APP_TIMEZONE=Africa/Cairo` in `.env` and ensure server OS clock is NTP-synced. |
