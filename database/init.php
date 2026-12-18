<?php

declare(strict_types=1);

/**
 * CLI script to initialize or verify the SQLite database schema and seed rows.
 *
 * Usage:
 *   php database/init.php
 */

require_once dirname(__DIR__) . '/src/bootstrap.php';

use DoseNest\Database\Connection;
use DoseNest\Database\Migrator;
use DoseNest\Support\Env;

$baseDir = dirname(__DIR__);
Env::load($baseDir . DIRECTORY_SEPARATOR . '.env');
$configLoader = require $baseDir . '/config/app.php';
$config = $configLoader($baseDir);

$pdo = Connection::make($config['db_path']);
$migrator = new Migrator($pdo, $baseDir . '/database/schema.sql');
$migrator->migrate();

$boxesCount = (int) $pdo->query('SELECT COUNT(*) FROM boxes')->fetchColumn();
$deviceCount = (int) $pdo->query('SELECT COUNT(*) FROM device_status')->fetchColumn();

echo "Database initialized successfully at: {$config['db_path']}\n";
echo "Boxes seeded: {$boxesCount}\n";
echo "Device status rows: {$deviceCount}\n";
