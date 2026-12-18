<?php

declare(strict_types=1);

use DoseNest\Support\Env;

/**
 * Resolve configuration from environment variables with conservative defaults.
 * Supports passing a custom base directory for testing.
 */
return static function (string $baseDir): array {
    $dbPath = Env::get('DB_PATH', 'database/dose_nest.sqlite') ?? 'database/dose_nest.sqlite';
    $isAbsoluteDb = $dbPath === ':memory:'
        || str_starts_with($dbPath, '/')
        || (strlen($dbPath) >= 3 && ctype_alpha($dbPath[0]) && $dbPath[1] === ':' && ($dbPath[2] === '/' || $dbPath[2] === '\\'));

    if (!$isAbsoluteDb) {
        $dbPath = $baseDir . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $dbPath);
    }

    $appKey = Env::get('APP_API_KEY', '') ?? '';
    $appKeyHash = Env::get('APP_API_KEY_HASH', '') ?? '';
    $deviceKey = Env::get('DEVICE_API_KEY', '') ?? '';
    $deviceKeyHash = Env::get('DEVICE_API_KEY_HASH', '') ?? '';

    return [
        'base_dir' => $baseDir,
        'env' => Env::get('APP_ENV', 'local') ?? 'local',
        'debug' => Env::getBool('APP_DEBUG', false),
        'timezone' => Env::get('APP_TIMEZONE', 'Africa/Cairo') ?? 'Africa/Cairo',
        'db_path' => $dbPath,
        'auth' => [
            // Store only SHA-256 hashes in runtime config so plain keys are not propagated further
            'app_key_hash' => $appKeyHash !== ''
                ? strtolower($appKeyHash)
                : ($appKey !== '' ? hash('sha256', $appKey) : ''),
            'device_key_hash' => $deviceKeyHash !== ''
                ? strtolower($deviceKeyHash)
                : ($deviceKey !== '' ? hash('sha256', $deviceKey) : ''),
        ],
        'scheduling' => [
            'grace_seconds' => max(30, Env::getInt('SCHEDULE_GRACE_SECONDS', 300)),
            'command_retry_timeout_seconds' => max(5, Env::getInt('COMMAND_RETRY_TIMEOUT_SECONDS', 15)),
            'command_max_attempts' => max(1, Env::getInt('COMMAND_MAX_ATTEMPTS', 5)),
            'device_offline_timeout_seconds' => max(10, Env::getInt('DEVICE_OFFLINE_TIMEOUT_SECONDS', 60)),
        ],
        'rate_limit' => [
            'max_requests' => max(0, Env::getInt('RATE_LIMIT_MAX_REQUESTS', 120)),
            'window_seconds' => max(1, Env::getInt('RATE_LIMIT_WINDOW_SECONDS', 60)),
            'storage_dir' => $baseDir . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'ratelimit',
        ],
        'log_path' => $baseDir . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'app.log',
    ];
};
