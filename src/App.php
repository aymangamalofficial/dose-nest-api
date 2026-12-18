<?php

declare(strict_types=1);

namespace DoseNest;

use DoseNest\Auth\ApiKeyAuth;
use DoseNest\Controllers\AssignmentController;
use DoseNest\Controllers\BoxController;
use DoseNest\Controllers\DeviceController;
use DoseNest\Controllers\DoseLogController;
use DoseNest\Controllers\MedicationController;
use DoseNest\Controllers\ScheduleController;
use DoseNest\Database\Connection;
use DoseNest\Database\Migrator;
use DoseNest\Docs\DocsRenderer;
use DoseNest\Router\Router;
use DoseNest\Services\AssignmentService;
use DoseNest\Services\BoxService;
use DoseNest\Services\DeviceService;
use DoseNest\Services\DoseLogService;
use DoseNest\Services\MedicationService;
use DoseNest\Services\ScheduleService;
use DoseNest\Services\SchedulingEngine;
use DoseNest\Support\Logger;
use DoseNest\Support\RateLimiter;
use DoseNest\Support\Request;
use DoseNest\Support\Response;
use DoseNest\Support\Time;
use PDO;

/**
 * Application composition root: wires configuration, database, auth, services, and routes.
 */
final class App
{
    public readonly PDO $pdo;
    public readonly Router $router;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(private readonly array $config)
    {
        date_default_timezone_set($this->config['timezone']);

        $this->pdo = Connection::make($this->config['db_path']);
        $migrator = new Migrator($this->pdo, $this->config['base_dir'] . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'schema.sql');
        $migrator->ensureInitialized();

        $auth = new ApiKeyAuth(
            (string) ($this->config['auth']['app_key_hash'] ?? ''),
            (string) ($this->config['auth']['device_key_hash'] ?? '')
        );

        $rateLimiter = new RateLimiter(
            (int) ($this->config['rate_limit']['max_requests'] ?? 0),
            (int) ($this->config['rate_limit']['window_seconds'] ?? 60),
            (string) ($this->config['rate_limit']['storage_dir'] ?? sys_get_temp_dir())
        );

        $logger = new Logger((string) ($this->config['log_path'] ?? sys_get_temp_dir() . '/app.log'));

        $this->router = new Router($auth, $rateLimiter, $logger, (bool) ($this->config['debug'] ?? false));
        $this->registerRoutes();
    }

    public function handle(Request $request): Response
    {
        return $this->router->dispatch($request);
    }

    private function registerRoutes(): void
    {
        $timezone = (string) $this->config['timezone'];
        $sched = $this->config['scheduling'];

        $boxService = new BoxService($this->pdo, (int) $sched['device_offline_timeout_seconds']);
        $medicationService = new MedicationService($this->pdo);
        $assignmentService = new AssignmentService($this->pdo);
        $scheduleService = new ScheduleService($this->pdo);
        $doseLogService = new DoseLogService($this->pdo, $timezone);
        $schedulingEngine = new SchedulingEngine(
            $this->pdo,
            $timezone,
            (int) $sched['grace_seconds'],
            (int) $sched['command_retry_timeout_seconds'],
            (int) $sched['command_max_attempts']
        );
        $deviceService = new DeviceService(
            $this->pdo,
            $schedulingEngine,
            (int) $sched['command_retry_timeout_seconds'],
            (int) $sched['command_max_attempts']
        );

        $boxController = new BoxController($boxService);
        $medicationController = new MedicationController($medicationService);
        $assignmentController = new AssignmentController($assignmentService);
        $scheduleController = new ScheduleController($scheduleService);
        $doseLogController = new DoseLogController($doseLogService);
        $deviceController = new DeviceController($deviceService);

        // Public documentation portal (HTML)
        $docsRenderer = new DocsRenderer((string) $this->config['base_dir']);
        $this->router->add('GET', '/', null, static fn (): Response => $docsRenderer->render('readme'));
        $this->router->add('GET', '/docs', null, static fn (): Response => $docsRenderer->render('readme'));
        $this->router->add('GET', '/docs/{slug}', null, static function (Request $req, array $params) use ($docsRenderer): Response {
            return $docsRenderer->render((string) ($params['slug'] ?? ''));
        });

        // Public health check
        $this->router->add('GET', '/api/health', null, static function () use ($timezone): Response {
            return Response::success([
                'status' => 'ok',
                'timezone' => $timezone,
                'timestamp' => Time::nowUtcString(),
            ], 'Service is healthy');
        });

        // Flutter Mobile App Endpoints (APP_API_KEY)
        $app = ApiKeyAuth::SCOPE_APP;
        $this->router->add('GET', '/api/boxes', $app, [$boxController, 'index']);
        $this->router->add('GET', '/api/boxes/{id}', $app, [$boxController, 'show']);

        $this->router->add('GET', '/api/medications', $app, [$medicationController, 'index']);
        $this->router->add('POST', '/api/medications', $app, [$medicationController, 'store']);
        $this->router->add('GET', '/api/medications/{id}', $app, [$medicationController, 'show']);
        $this->router->add('PUT', '/api/medications/{id}', $app, [$medicationController, 'update']);
        $this->router->add('DELETE', '/api/medications/{id}', $app, [$medicationController, 'destroy']);

        $this->router->add('GET', '/api/assignments', $app, [$assignmentController, 'index']);
        $this->router->add('POST', '/api/assignments', $app, [$assignmentController, 'store']);
        $this->router->add('GET', '/api/assignments/{id}', $app, [$assignmentController, 'show']);
        $this->router->add('PUT', '/api/assignments/{id}', $app, [$assignmentController, 'update']);
        $this->router->add('DELETE', '/api/assignments/{id}', $app, [$assignmentController, 'destroy']);

        $this->router->add('GET', '/api/schedules', $app, [$scheduleController, 'index']);
        $this->router->add('POST', '/api/schedules', $app, [$scheduleController, 'store']);
        $this->router->add('GET', '/api/schedules/{id}', $app, [$scheduleController, 'show']);
        $this->router->add('PUT', '/api/schedules/{id}', $app, [$scheduleController, 'update']);
        $this->router->add('DELETE', '/api/schedules/{id}', $app, [$scheduleController, 'destroy']);

        $this->router->add('GET', '/api/dose-logs', $app, [$doseLogController, 'index']);
        $this->router->add('GET', '/api/dose-logs/{id}', $app, [$doseLogController, 'show']);
        $this->router->add('POST', '/api/dose-logs/{id}/confirm', $app, [$doseLogController, 'confirm']);

        // Embedded ESP32 Endpoints (DEVICE_API_KEY)
        $device = ApiKeyAuth::SCOPE_DEVICE;
        $this->router->add('GET', '/api/device/commands/next', $device, [$deviceController, 'nextCommand']);
        $this->router->add('POST', '/api/device/commands/{id}/complete', $device, [$deviceController, 'completeCommand']);
        $this->router->add('POST', '/api/device/heartbeat', $device, [$deviceController, 'heartbeat']);
        $this->router->add('POST', '/api/device/boxes/status', $device, [$deviceController, 'boxesStatus']);
    }
}
