<?php

declare(strict_types=1);

namespace DoseNest\Tests;

use AssertionError;

/**
 * Minimal zero-dependency assertion and test runner helper.
 */
final class TestRunner
{
    private int $passed = 0;
    private int $failed = 0;

    /** @var list<string> */
    private array $failures = [];

    public function test(string $name, callable $fn): void
    {
        try {
            $fn($this);
            $this->passed++;
            echo "[PASS] {$name}\n";
        } catch (\Throwable $e) {
            $this->failed++;
            $msg = "[FAIL] {$name}: {$e->getMessage()} ({$e->getFile()}:{$e->getLine()})";
            $this->failures[] = $msg;
            echo "{$msg}\n";
        }
    }

    public function assertSame(mixed $expected, mixed $actual, string $message = ''): void
    {
        if ($expected !== $actual) {
            $exp = var_export($expected, true);
            $act = var_export($actual, true);
            throw new AssertionError(($message !== '' ? "{$message} - " : '') . "Expected {$exp}, got {$act}");
        }
    }

    public function assertTrue(bool $condition, string $message = 'Expected true'): void
    {
        if (!$condition) {
            throw new AssertionError($message);
        }
    }

    public function assertFalse(bool $condition, string $message = 'Expected false'): void
    {
        if ($condition) {
            throw new AssertionError($message);
        }
    }

    public function assertNotNull(mixed $value, string $message = 'Expected non-null value'): void
    {
        if ($value === null) {
            throw new AssertionError($message);
        }
    }

    public function assertNull(mixed $value, string $message = 'Expected null value'): void
    {
        if ($value !== null) {
            throw new AssertionError($message . ' (got ' . var_export($value, true) . ')');
        }
    }

    public function assertArrayHasKey(string|int $key, array $array, string $message = ''): void
    {
        if (!array_key_exists($key, $array)) {
            throw new AssertionError(($message !== '' ? "{$message} - " : '') . "Missing key '{$key}'");
        }
    }

    public function summary(): int
    {
        $total = $this->passed + $this->failed;
        echo "\n----------------------------------------\n";
        echo "Tests run: {$total}, Passed: {$this->passed}, Failed: {$this->failed}\n";
        if ($this->failures !== []) {
            echo "Failures:\n" . implode("\n", $this->failures) . "\n";
        }
        return $this->failed === 0 ? 0 : 1;
    }
}
