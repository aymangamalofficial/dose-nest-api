<?php

declare(strict_types=1);

use DoseNest\App;
use DoseNest\Support\Env;
use DoseNest\Support\Request;

$baseDir = dirname(__DIR__);
require_once $baseDir . '/src/bootstrap.php';

Env::load($baseDir . DIRECTORY_SEPARATOR . '.env');
$configLoader = require $baseDir . '/config/app.php';
$config = $configLoader($baseDir);

$app = new App($config);
$response = $app->handle(Request::fromGlobals());
$response->send();
