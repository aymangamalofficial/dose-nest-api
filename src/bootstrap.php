<?php

declare(strict_types=1);

/**
 * Simple zero-dependency PSR-4 autoloader for the DoseNest namespace.
 */
spl_autoload_register(static function (string $class): void {
    $prefix = 'DoseNest\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relative = substr($class, strlen($prefix));
    $file = __DIR__ . DIRECTORY_SEPARATOR . str_replace('\\', DIRECTORY_SEPARATOR, $relative) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});
