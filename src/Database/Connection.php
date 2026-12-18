<?php

declare(strict_types=1);

namespace DoseNest\Database;

use PDO;
use RuntimeException;

/**
 * Creates configured PDO connections to the SQLite database.
 */
final class Connection
{
    /**
     * Open a SQLite PDO connection with foreign keys, WAL mode, and busy timeout enabled.
     */
    public static function make(string $dbPath): PDO
    {
        if ($dbPath !== ':memory:') {
            $dir = dirname($dbPath);
            if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
                throw new RuntimeException("Unable to create database directory: {$dir}");
            }
        }

        $pdo = new PDO('sqlite:' . $dbPath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ]);

        $pdo->exec('PRAGMA foreign_keys = ON;');
        $pdo->exec('PRAGMA busy_timeout = 5000;');

        if ($dbPath !== ':memory:') {
            $pdo->exec('PRAGMA journal_mode = WAL;');
            $pdo->exec('PRAGMA synchronous = NORMAL;');
        }

        return $pdo;
    }
}
