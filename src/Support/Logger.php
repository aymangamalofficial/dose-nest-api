<?php

declare(strict_types=1);

namespace DoseNest\Support;

/**
 * Simple file logger that never writes secrets or request API keys.
 */
final class Logger
{
    public function __construct(private readonly string $logPath)
    {
    }

    /**
     * @param array<string, mixed> $context
     */
    public function error(string $message, array $context = []): void
    {
        $this->write('ERROR', $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function info(string $message, array $context = []): void
    {
        $this->write('INFO', $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function write(string $level, string $message, array $context): void
    {
        $dir = dirname($this->logPath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        $safeContext = $this->redactSecrets($context);
        $entry = sprintf(
            "[%s] %s: %s%s\n",
            Time::nowUtcString(),
            $level,
            $message,
            $safeContext !== [] ? ' ' . json_encode($safeContext, JSON_UNESCAPED_SLASHES) : ''
        );

        @file_put_contents($this->logPath, $entry, FILE_APPEND | LOCK_EX);
    }

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private function redactSecrets(array $context): array
    {
        $redacted = [];
        foreach ($context as $key => $value) {
            $lower = strtolower((string) $key);
            if (str_contains($lower, 'key') || str_contains($lower, 'secret') || str_contains($lower, 'token')) {
                $redacted[$key] = '[REDACTED]';
                continue;
            }
            $redacted[$key] = is_array($value) ? $this->redactSecrets($value) : $value;
        }

        return $redacted;
    }
}
