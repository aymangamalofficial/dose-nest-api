<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';
require_once __DIR__ . '/TestRunner.php';

use DoseNest\App;
use DoseNest\Database\Connection;
use DoseNest\Database\Migrator;
use DoseNest\Support\Request;
use DoseNest\Support\Response;
use DoseNest\Support\Time;
use DoseNest\Tests\TestRunner;

$baseDir = dirname(__DIR__);
$appKey = 'test-app-secret-key-123456';
$deviceKey = 'test-device-secret-key-654321';

/**
 * Helper to create a fresh App instance backed by a temporary SQLite database file.
 *
 * @return array{app: App, dbFile: string, rateDir: string}
 */
$createFreshApp = static function (int $rateLimitMax = 0) use ($baseDir, $appKey, $deviceKey): array {
    $tempBase = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dosenest_test_' . bin2hex(random_bytes(6));
    mkdir($tempBase, 0755, true);
    $dbFile = $tempBase . DIRECTORY_SEPARATOR . 'test.sqlite';
    $rateDir = $tempBase . DIRECTORY_SEPARATOR . 'ratelimit';

    $config = [
        'base_dir' => $baseDir,
        'env' => 'testing',
        'debug' => true,
        'timezone' => 'Africa/Cairo',
        'db_path' => $dbFile,
        'auth' => [
            'app_key_hash' => hash('sha256', $appKey),
            'device_key_hash' => hash('sha256', $deviceKey),
        ],
        'scheduling' => [
            'grace_seconds' => 300,
            'command_retry_timeout_seconds' => 15,
            'command_max_attempts' => 3,
            'device_offline_timeout_seconds' => 60,
        ],
        'rate_limit' => [
            'max_requests' => $rateLimitMax,
            'window_seconds' => 60,
            'storage_dir' => $rateDir,
        ],
        'log_path' => $tempBase . DIRECTORY_SEPARATOR . 'test.log',
    ];

    return [
        'app' => new App($config),
        'dbFile' => $dbFile,
        'rateDir' => $rateDir,
    ];
};

$dispatch = static function (
    App $app,
    string $method,
    string $path,
    ?string $apiKey = null,
    ?array $jsonBody = null,
    array $query = [],
    ?string $rawBodyOverride = null
): Response {
    $headers = [];
    if ($apiKey !== null) {
        $headers['X-API-KEY'] = $apiKey;
    }
    $raw = $rawBodyOverride ?? ($jsonBody !== null ? (string) json_encode($jsonBody) : '');
    return $app->handle(new Request($method, $path, $headers, $query, $raw, '127.0.0.1'));
};

$runner = new TestRunner();

// 1. Database initialization & initial 3 boxes
$runner->test('Database initializes schema, 3 boxes, and 1 device_status row idempotently', static function (TestRunner $t) use ($createFreshApp, $baseDir): void {
    $ctx = $createFreshApp();
    $app = $ctx['app'];

    $boxCount = (int) $app->pdo->query('SELECT COUNT(*) FROM boxes')->fetchColumn();
    $t->assertSame(3, $boxCount);

    $numbers = $app->pdo->query('SELECT box_number FROM boxes ORDER BY box_number ASC')->fetchAll(PDO::FETCH_COLUMN);
    $t->assertSame([1, 2, 3], array_map('intval', $numbers));

    $deviceCount = (int) $app->pdo->query('SELECT COUNT(*) FROM device_status')->fetchColumn();
    $t->assertSame(1, $deviceCount);

    // Re-running Migrator::migrate() remains idempotent
    $migrator = new Migrator($app->pdo, $baseDir . '/database/schema.sql');
    $migrator->migrate();
    $t->assertSame(3, (int) $app->pdo->query('SELECT COUNT(*) FROM boxes')->fetchColumn());
});

// 2. Authentication & scope enforcement
$runner->test('Authentication rejects missing/invalid keys (401) and cross-client access (403)', static function (TestRunner $t) use ($createFreshApp, $dispatch, $appKey, $deviceKey): void {
    $app = $createFreshApp()['app'];

    // Public health check works without key
    $res = $dispatch($app, 'GET', '/api/health');
    $t->assertSame(200, $res->statusCode);
    $t->assertTrue($res->payload['success']);

    // Missing key -> 401
    $res = $dispatch($app, 'GET', '/api/boxes');
    $t->assertSame(401, $res->statusCode);
    $t->assertFalse($res->payload['success']);

    // Invalid key -> 401
    $res = $dispatch($app, 'GET', '/api/boxes', 'wrong-key');
    $t->assertSame(401, $res->statusCode);

    // DEVICE key on APP route -> 403
    $res = $dispatch($app, 'GET', '/api/boxes', $deviceKey);
    $t->assertSame(403, $res->statusCode);

    $res = $dispatch($app, 'POST', '/api/medications', $deviceKey, ['name' => 'A', 'dosage' => '10mg']);
    $t->assertSame(403, $res->statusCode);

    // APP key on DEVICE route -> 403
    $res = $dispatch($app, 'GET', '/api/device/commands/next', $appKey);
    $t->assertSame(403, $res->statusCode);

    $res = $dispatch($app, 'POST', '/api/device/heartbeat', $appKey, ['firmware_version' => '1.0.0']);
    $t->assertSame(403, $res->statusCode);

    // APP key on APP route -> 200
    $res = $dispatch($app, 'GET', '/api/boxes', $appKey);
    $t->assertSame(200, $res->statusCode);
    $t->assertSame(3, count($res->payload['data']['boxes']));
});

// 3. Medications CRUD & deletion protection
$runner->test('Medications CRUD, validation errors, and conflict protection', static function (TestRunner $t) use ($createFreshApp, $dispatch, $appKey): void {
    $app = $createFreshApp()['app'];

    // Validation error
    $res = $dispatch($app, 'POST', '/api/medications', $appKey, ['name' => '']);
    $t->assertSame(422, $res->statusCode);
    $t->assertArrayHasKey('name', $res->payload['errors']);
    $t->assertArrayHasKey('dosage', $res->payload['errors']);

    // Create
    $res = $dispatch($app, 'POST', '/api/medications', $appKey, [
        'name' => 'Metformin',
        'dosage' => '500mg',
        'description' => 'Take after breakfast',
    ]);
    $t->assertSame(201, $res->statusCode);
    $medId = $res->payload['data']['id'];
    $t->assertSame('Metformin', $res->payload['data']['name']);

    // Read one & list
    $res = $dispatch($app, 'GET', "/api/medications/{$medId}", $appKey);
    $t->assertSame(200, $res->statusCode);
    $res = $dispatch($app, 'GET', '/api/medications', $appKey);
    $t->assertSame(200, $res->statusCode);
    $t->assertSame(1, count($res->payload['data']['medications']));

    // Update
    $res = $dispatch($app, 'PUT', "/api/medications/{$medId}", $appKey, [
        'name' => 'Metformin XR',
        'dosage' => '750mg',
        'description' => null,
    ]);
    $t->assertSame(200, $res->statusCode);
    $t->assertSame('Metformin XR', $res->payload['data']['name']);
    $t->assertNull($res->payload['data']['description']);

    // Delete
    $res = $dispatch($app, 'DELETE', "/api/medications/{$medId}", $appKey);
    $t->assertSame(200, $res->statusCode);

    // Get deleted -> 404
    $res = $dispatch($app, 'GET', "/api/medications/{$medId}", $appKey);
    $t->assertSame(404, $res->statusCode);
});

// 4. Assignments & Schedules validation and conflict rules
$runner->test('Assignments and Schedules enforce box constraints, date/time validation, and overlap conflicts', static function (TestRunner $t) use ($createFreshApp, $dispatch, $appKey): void {
    $app = $createFreshApp()['app'];

    $med1 = $dispatch($app, 'POST', '/api/medications', $appKey, ['name' => 'Med A', 'dosage' => '10mg'])->payload['data']['id'];
    $med2 = $dispatch($app, 'POST', '/api/medications', $appKey, ['name' => 'Med B', 'dosage' => '20mg'])->payload['data']['id'];

    // Invalid box_id (4) and end_date < start_date
    $res = $dispatch($app, 'POST', '/api/assignments', $appKey, [
        'medication_id' => $med1,
        'box_id' => 4,
        'start_date' => '2026-12-20',
        'end_date' => '2026-12-10',
    ]);
    $t->assertSame(422, $res->statusCode);
    $t->assertArrayHasKey('box_id', $res->payload['errors']);
    $t->assertArrayHasKey('end_date', $res->payload['errors']);

    // Valid assignment in Box 2
    $res = $dispatch($app, 'POST', '/api/assignments', $appKey, [
        'medication_id' => $med1,
        'box_id' => 2,
        'quantity' => 14,
        'start_date' => '2026-12-18',
        'end_date' => '2026-12-31',
    ]);
    $t->assertSame(201, $res->statusCode);
    $assignId = $res->payload['data']['id'];

    // Overlapping active assignment in Box 2 -> 409 Conflict
    $res = $dispatch($app, 'POST', '/api/assignments', $appKey, [
        'medication_id' => $med2,
        'box_id' => 2,
        'start_date' => '2026-12-25',
    ]);
    $t->assertSame(409, $res->statusCode);

    // Deleting referenced medication -> 409 Conflict
    $res = $dispatch($app, 'DELETE', "/api/medications/{$med1}", $appKey);
    $t->assertSame(409, $res->statusCode);

    // Invalid schedule time and weekday
    $res = $dispatch($app, 'POST', '/api/schedules', $appKey, [
        'assignment_id' => $assignId,
        'scheduled_time' => '25:99',
        'days_of_week' => ['MON', 'FUNDAY'],
    ]);
    $t->assertSame(422, $res->statusCode);
    $t->assertArrayHasKey('scheduled_time', $res->payload['errors']);
    $t->assertArrayHasKey('days_of_week', $res->payload['errors']);

    // Valid schedule normalizing weekday names
    $res = $dispatch($app, 'POST', '/api/schedules', $appKey, [
        'assignment_id' => $assignId,
        'scheduled_time' => '14:00',
        'days_of_week' => ['FRI', 'MON'],
    ]);
    $t->assertSame(201, $res->statusCode);
    $t->assertSame([1, 5], $res->payload['data']['days_of_week']);

    // Duplicate overlapping weekday + time -> 409 Conflict
    $res = $dispatch($app, 'POST', '/api/schedules', $appKey, [
        'assignment_id' => $assignId,
        'scheduled_time' => '14:00',
        'days_of_week' => [5, 6],
    ]);
    $t->assertSame(409, $res->statusCode);
});

// 5. Scheduling engine, polling, retry lease, duplicate prevention, and confirmation separation
$runner->test('Scheduling engine generates command once, supports safe retry, and separates opened from confirmed', static function (TestRunner $t) use ($createFreshApp, $dispatch, $appKey, $deviceKey): void {
    $app = $createFreshApp()['app'];

    // Freeze time to 2026-12-18 13:59:00 Africa/Cairo (Friday = ISO weekday 5) -> 11:59:00 UTC
    Time::setTestNow(new DateTimeImmutable('2026-12-18T11:59:00Z'));

    $medId = $dispatch($app, 'POST', '/api/medications', $appKey, ['name' => 'Aspirin', 'dosage' => '100mg'])->payload['data']['id'];
    $assignId = $dispatch($app, 'POST', '/api/assignments', $appKey, [
        'medication_id' => $medId,
        'box_id' => 2,
        'start_date' => '2026-12-18',
        'end_date' => '2026-12-20',
    ])->payload['data']['id'];

    // Active Friday schedule at 14:00 Cairo
    $dispatch($app, 'POST', '/api/schedules', $appKey, [
        'assignment_id' => $assignId,
        'scheduled_time' => '14:00',
        'days_of_week' => [5],
        'is_active' => true,
    ]);

    // Inactive schedule at 14:00 (must NOT fire)
    $assignBox1 = $dispatch($app, 'POST', '/api/assignments', $appKey, [
        'medication_id' => $medId,
        'box_id' => 1,
        'start_date' => '2026-12-18',
    ])->payload['data']['id'];
    $dispatch($app, 'POST', '/api/schedules', $appKey, [
        'assignment_id' => $assignBox1,
        'scheduled_time' => '14:00',
        'days_of_week' => [5],
        'is_active' => false,
    ]);

    // Wrong weekday schedule on Box 3 (Thursday=4, today is Friday=5, must NOT fire)
    $assignBox3 = $dispatch($app, 'POST', '/api/assignments', $appKey, [
        'medication_id' => $medId,
        'box_id' => 3,
        'start_date' => '2026-12-18',
    ])->payload['data']['id'];
    $dispatch($app, 'POST', '/api/schedules', $appKey, [
        'assignment_id' => $assignBox3,
        'scheduled_time' => '14:00',
        'days_of_week' => [4],
        'is_active' => true,
    ]);

    // Before 14:00 Cairo -> no commands
    $res = $dispatch($app, 'GET', '/api/device/commands/next', $deviceKey);
    $t->assertSame(200, $res->statusCode);
    $t->assertNull($res->payload['data']['command']);

    // Advance to 14:00:05 Cairo (12:00:05 UTC)
    Time::setTestNow(new DateTimeImmutable('2026-12-18T12:00:05Z'));
    $res = $dispatch($app, 'GET', '/api/device/commands/next', $deviceKey);
    $t->assertSame(200, $res->statusCode);
    $t->assertSame(2, $res->payload['data']['box_id']);
    $t->assertSame(2, $res->payload['data']['box_number']);
    $t->assertSame('OPEN', $res->payload['data']['action']);
    $t->assertSame('GREEN', $res->payload['data']['led']);
    $t->assertSame(1, $res->payload['data']['attempts']);
    $commandId = $res->payload['data']['command_id'];

    // Repeated polling 3 seconds later -> still in-flight, returns null, no duplicate command
    Time::setTestNow(new DateTimeImmutable('2026-12-18T12:00:08Z'));
    $res = $dispatch($app, 'GET', '/api/device/commands/next', $deviceKey);
    $t->assertNull($res->payload['data']['command']);
    $t->assertSame(1, (int) $app->pdo->query('SELECT COUNT(*) FROM device_commands')->fetchColumn());
    $t->assertSame(1, (int) $app->pdo->query('SELECT COUNT(*) FROM dose_logs')->fetchColumn());

    // Simulate Wi-Fi drop: poll 20 seconds later (> 15s retry timeout) -> re-delivers SAME command_id
    Time::setTestNow(new DateTimeImmutable('2026-12-18T12:00:28Z'));
    $res = $dispatch($app, 'GET', '/api/device/commands/next', $deviceKey);
    $t->assertSame($commandId, $res->payload['data']['command_id']);
    $t->assertSame(2, $res->payload['data']['attempts']);

    // Device completes command
    $res = $dispatch($app, 'POST', "/api/device/commands/{$commandId}/complete", $deviceKey, [
        'status' => 'executed',
        'box_id' => 2,
        'executed_at' => '2026-12-18T14:00:30+02:00',
    ]);
    $t->assertSame(200, $res->statusCode);
    $t->assertSame('executed', $res->payload['data']['status']);
    $doseLogId = $res->payload['data']['dose_log_id'];

    // Idempotent duplicate ACK succeeds
    $res = $dispatch($app, 'POST', "/api/device/commands/{$commandId}/complete", $deviceKey, [
        'status' => 'executed',
        'box_id' => 2,
    ]);
    $t->assertSame(200, $res->statusCode);

    // Conflicting ACK ('failed' after 'executed') -> 409 Conflict
    $res = $dispatch($app, 'POST', "/api/device/commands/{$commandId}/complete", $deviceKey, [
        'status' => 'failed',
    ]);
    $t->assertSame(409, $res->statusCode);

    // Verify dose_log is 'opened', NOT 'confirmed'
    $logRes = $dispatch($app, 'GET', "/api/dose-logs/{$doseLogId}", $appKey);
    $t->assertSame('opened', $logRes->payload['data']['status']);
    $t->assertNotNull($logRes->payload['data']['opened_at']);
    $t->assertNull($logRes->payload['data']['confirmed_at']);

    // Explicit intake confirmation from Flutter app
    $confirmRes = $dispatch($app, 'POST', "/api/dose-logs/{$doseLogId}/confirm", $appKey, [
        'notes' => 'Patient took tablet with water',
    ]);
    $t->assertSame(200, $confirmRes->statusCode);
    $t->assertSame('confirmed', $confirmRes->payload['data']['status']);
    $t->assertNotNull($confirmRes->payload['data']['confirmed_at']);

    Time::setTestNow(null);
});

// 6. Missed dose & failed command handling
$runner->test('Overdue schedules mark missed without auto-opening and failed commands update dose logs', static function (TestRunner $t) use ($createFreshApp, $dispatch, $appKey, $deviceKey): void {
    $app = $createFreshApp()['app'];

    // Created at 10:00 Cairo (08:00 UTC) for 10:00 Cairo
    Time::setTestNow(new DateTimeImmutable('2026-12-18T08:00:00Z'));
    $medId = $dispatch($app, 'POST', '/api/medications', $appKey, ['name' => 'Vitamin D', 'dosage' => '1000IU'])->payload['data']['id'];
    $assignId = $dispatch($app, 'POST', '/api/assignments', $appKey, [
        'medication_id' => $medId,
        'box_id' => 1,
        'start_date' => '2026-12-18',
    ])->payload['data']['id'];
    $dispatch($app, 'POST', '/api/schedules', $appKey, [
        'assignment_id' => $assignId,
        'scheduled_time' => '10:00',
        'days_of_week' => [5],
    ]);

    // Jump to 10:10 Cairo (past 300s grace window) without ever polling at 10:00
    Time::setTestNow(new DateTimeImmutable('2026-12-18T08:10:00Z'));
    $res = $dispatch($app, 'GET', '/api/device/commands/next', $deviceKey);
    $t->assertNull($res->payload['data']['command']);
    $t->assertSame(0, (int) $app->pdo->query('SELECT COUNT(*) FROM device_commands')->fetchColumn());

    // Dose log recorded as 'missed'
    $logs = $dispatch($app, 'GET', '/api/dose-logs', $appKey, null, ['status' => 'missed']);
    $t->assertSame(1, count($logs->payload['data']['dose_logs']));
    $t->assertSame('missed', $logs->payload['data']['dose_logs'][0]['status']);

    // Now test explicit device failure reporting at 11:00 Cairo
    $dispatch($app, 'POST', '/api/schedules', $appKey, [
        'assignment_id' => $assignId,
        'scheduled_time' => '11:00',
        'days_of_week' => [5],
    ]);
    Time::setTestNow(new DateTimeImmutable('2026-12-18T09:00:10Z'));
    $cmd = $dispatch($app, 'GET', '/api/device/commands/next', $deviceKey)->payload['data'];
    $cmdId = $cmd['command_id'];

    $failRes = $dispatch($app, 'POST', "/api/device/commands/{$cmdId}/complete", $deviceKey, [
        'status' => 'failed',
        'error_message' => 'Unable to unlock box',
    ]);
    $t->assertSame(200, $failRes->statusCode);
    $t->assertSame('failed', $failRes->payload['data']['status']);
    $doseLogId = $failRes->payload['data']['dose_log_id'];

    $logRes = $dispatch($app, 'GET', "/api/dose-logs/{$doseLogId}", $appKey);
    $t->assertSame('failed', $logRes->payload['data']['status']);

    $boxRes = $dispatch($app, 'GET', '/api/boxes/1', $appKey);
    $t->assertSame('error', $boxRes->payload['data']['status']);
    $t->assertSame('RED', $boxRes->payload['data']['led_status']);

    Time::setTestNow(null);
});

// 7. Heartbeat, box status reporting, and dose-log filters/pagination
$runner->test('Device heartbeat, box status validation, and dose log filtering/pagination work', static function (TestRunner $t) use ($createFreshApp, $dispatch, $appKey, $deviceKey): void {
    $app = $createFreshApp()['app'];
    Time::setTestNow(new DateTimeImmutable('2026-12-18T12:00:00Z'));

    // Heartbeat
    $hb = $dispatch($app, 'POST', '/api/device/heartbeat', $deviceKey, [
        'firmware_version' => '1.0.0',
        'uptime_seconds' => 3600,
    ]);
    $t->assertSame(200, $hb->statusCode);
    $t->assertTrue($hb->payload['data']['is_online']);
    $t->assertSame('1.0.0', $hb->payload['data']['firmware_version']);

    // Invalid box status payload
    $badBox = $dispatch($app, 'POST', '/api/device/boxes/status', $deviceKey, [
        'boxes' => [
            ['box_number' => 4, 'led_status' => 'PURPLE', 'lock_status' => 'OPENED'],
        ],
    ]);
    $t->assertSame(422, $badBox->statusCode);

    // Valid box status update
    $goodBox = $dispatch($app, 'POST', '/api/device/boxes/status', $deviceKey, [
        'boxes' => [
            ['box_number' => 1, 'led_status' => 'OFF', 'lock_status' => 'LOCKED'],
            ['box_number' => 2, 'led_status' => 'GREEN', 'lock_status' => 'UNLOCKED'],
            ['box_number' => 3, 'led_status' => 'OFF', 'lock_status' => 'LOCKED'],
        ],
    ]);
    $t->assertSame(200, $goodBox->statusCode);
    $boxesRes = $dispatch($app, 'GET', '/api/boxes', $appKey);
    $t->assertTrue($boxesRes->payload['data']['device_status']['is_online']);
    $t->assertSame('UNLOCKED', $boxesRes->payload['data']['boxes'][1]['lock_status']);
    $t->assertSame('open', $boxesRes->payload['data']['boxes'][1]['status']);

    // Simulate offline timeout (> 60s)
    Time::setTestNow(new DateTimeImmutable('2026-12-18T12:02:00Z'));
    $boxesRes = $dispatch($app, 'GET', '/api/boxes', $appKey);
    $t->assertFalse($boxesRes->payload['data']['device_status']['is_online']);

    // Pagination & filter check on dose-logs
    $logsRes = $dispatch($app, 'GET', '/api/dose-logs', $appKey, null, [
        'date' => '2026-12-18',
        'box_id' => '2',
        'page' => '1',
        'per_page' => '10',
    ]);
    $t->assertSame(200, $logsRes->statusCode);
    $t->assertSame(1, $logsRes->payload['data']['pagination']['page']);
    $t->assertSame(10, $logsRes->payload['data']['pagination']['per_page']);

    Time::setTestNow(null);
});

// 8. HTTP error handling, malformed JSON, 405, and rate limiting
$runner->test('Malformed JSON (400), 404/405 routing, and rate limiting (429)', static function (TestRunner $t) use ($createFreshApp, $dispatch, $appKey): void {
    $app = $createFreshApp(2)['app'];

    // Request 1 (counted)
    $res1 = $dispatch($app, 'POST', '/api/medications', $appKey, null, [], '{bad json');
    $t->assertSame(400, $res1->statusCode);

    // 405 Method Not Allowed (PATCH /api/boxes) - route does not match method
    $res405 = $dispatch($app, 'PATCH', '/api/boxes', $appKey);
    $t->assertSame(405, $res405->statusCode);

    // Request 2 (counted)
    $res2 = $dispatch($app, 'GET', '/api/boxes', $appKey);
    $t->assertSame(200, $res2->statusCode);

    // Request 3 exceeds limit of 2 -> 429
    $res3 = $dispatch($app, 'GET', '/api/boxes', $appKey);
    $t->assertSame(429, $res3->statusCode);

    // Unknown route -> 404
    $appNoLimit = $createFreshApp(0)['app'];
    $res404 = $dispatch($appNoLimit, 'GET', '/api/unknown', $appKey);
    $t->assertSame(404, $res404->statusCode);
});

// 9. Command retry exhaustion & schedule/assignment update/delete
$runner->test('Command retry exhaustion marks command failed and assignment/schedule updates & deletes work', static function (TestRunner $t) use ($createFreshApp, $dispatch, $appKey, $deviceKey): void {
    $app = $createFreshApp()['app'];

    Time::setTestNow(new DateTimeImmutable('2026-12-18T06:00:00Z')); // 08:00 Cairo (Friday)
    $medId = $dispatch($app, 'POST', '/api/medications', $appKey, ['name' => 'Zinc', 'dosage' => '50mg'])->payload['data']['id'];
    $assignId = $dispatch($app, 'POST', '/api/assignments', $appKey, [
        'medication_id' => $medId,
        'box_id' => 3,
        'start_date' => '2026-12-18',
    ])->payload['data']['id'];
    $schedId = $dispatch($app, 'POST', '/api/schedules', $appKey, [
        'assignment_id' => $assignId,
        'scheduled_time' => '08:00',
        'days_of_week' => [5],
    ])->payload['data']['id'];

    // Attempt 1 at 08:00:05 Cairo
    Time::setTestNow(new DateTimeImmutable('2026-12-18T06:00:05Z'));
    $r1 = $dispatch($app, 'GET', '/api/device/commands/next', $deviceKey);
    $t->assertSame(1, $r1->payload['data']['attempts']);

    // Attempt 2 at +20s
    Time::setTestNow(new DateTimeImmutable('2026-12-18T06:00:25Z'));
    $r2 = $dispatch($app, 'GET', '/api/device/commands/next', $deviceKey);
    $t->assertSame(2, $r2->payload['data']['attempts']);

    // Attempt 3 (max_attempts = 3) at +40s
    Time::setTestNow(new DateTimeImmutable('2026-12-18T06:00:45Z'));
    $r3 = $dispatch($app, 'GET', '/api/device/commands/next', $deviceKey);
    $t->assertSame(3, $r3->payload['data']['attempts']);

    // Next poll after timeout (+65s): max attempts reached -> command marked failed, returns null
    Time::setTestNow(new DateTimeImmutable('2026-12-18T06:01:10Z'));
    $r4 = $dispatch($app, 'GET', '/api/device/commands/next', $deviceKey);
    $t->assertNull($r4->payload['data']['command']);
    $cmdStatus = $app->pdo->query("SELECT status FROM device_commands WHERE id = {$r1->payload['data']['command_id']}")->fetchColumn();
    $t->assertSame('failed', $cmdStatus);

    // Update & delete schedule and assignment
    $updSched = $dispatch($app, 'PUT', "/api/schedules/{$schedId}", $appKey, [
        'assignment_id' => $assignId,
        'scheduled_time' => '09:00',
        'days_of_week' => [1, 5],
        'is_active' => false,
    ]);
    $t->assertSame(200, $updSched->statusCode);
    $t->assertFalse($updSched->payload['data']['is_active']);

    $delSched = $dispatch($app, 'DELETE', "/api/schedules/{$schedId}", $appKey);
    $t->assertSame(200, $delSched->statusCode);

    $updAssign = $dispatch($app, 'PUT', "/api/assignments/{$assignId}", $appKey, [
        'medication_id' => $medId,
        'box_id' => 3,
        'quantity' => 30,
        'start_date' => '2026-12-18',
        'end_date' => '2026-12-25',
        'is_active' => true,
    ]);
    $t->assertSame(200, $updAssign->statusCode);
    $t->assertSame(30, $updAssign->payload['data']['quantity']);

    $delAssign = $dispatch($app, 'DELETE', "/api/assignments/{$assignId}", $appKey);
    $t->assertSame(200, $delAssign->statusCode);

    Time::setTestNow(null);
});

// 10. Live HTML Documentation Portal routes
$runner->test('Documentation portal serves README and docs pages safely while blocking invalid slugs', static function (TestRunner $t) use ($createFreshApp, $dispatch): void {
    $app = $createFreshApp()['app'];

    $home = $dispatch($app, 'GET', '/');
    $t->assertSame(200, $home->statusCode);
    $t->assertSame('text/html; charset=utf-8', $home->contentType);
    $t->assertTrue(str_contains((string) $home->rawBody, 'Dose Nest API'));

    $docsIndex = $dispatch($app, 'GET', '/docs');
    $t->assertSame(200, $docsIndex->statusCode);
    $t->assertSame('text/html; charset=utf-8', $docsIndex->contentType);

    $schemaDoc = $dispatch($app, 'GET', '/docs/02-DATABASE-SCHEMA');
    $t->assertSame(200, $schemaDoc->statusCode);
    $t->assertTrue(str_contains((string) $schemaDoc->rawBody, 'erDiagram'));
    $t->assertTrue(str_contains((string) $schemaDoc->rawBody, 'class="mermaid"'));

    $missing = $dispatch($app, 'GET', '/docs/does-not-exist');
    $t->assertSame(404, $missing->statusCode);

    $traversal = $dispatch($app, 'GET', '/docs/..%2F.env');
    $t->assertSame(404, $traversal->statusCode);
});

exit($runner->summary());
