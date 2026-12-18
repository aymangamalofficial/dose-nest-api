<?php

declare(strict_types=1);

namespace DoseNest\Support;

use DoseNest\Exceptions\ApiException;

/**
 * Simple file-backed fixed-window rate limiter keyed by client IP and scope.
 * Disabled automatically when $maxRequests <= 0.
 */
final class RateLimiter
{
    public function __construct(
        private readonly int $maxRequests,
        private readonly int $windowSeconds,
        private readonly string $storageDir
    ) {
    }

    public function check(string $clientIp, string $scope): void
    {
        if ($this->maxRequests <= 0) {
            return;
        }

        if (!is_dir($this->storageDir)) {
            @mkdir($this->storageDir, 0755, true);
        }

        $now = time();
        $windowStart = (int) (floor($now / $this->windowSeconds) * $this->windowSeconds);
        $bucketKey = hash('sha256', "{$scope}|{$clientIp}");
        $file = $this->storageDir . DIRECTORY_SEPARATOR . $bucketKey . '.json';

        $fp = @fopen($file, 'c+');
        if ($fp === false) {
            // Fail open on filesystem lock issue rather than breaking medical device polling
            return;
        }

        try {
            if (!flock($fp, LOCK_EX)) {
                return;
            }

            $raw = stream_get_contents($fp);
            $state = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;

            $count = 0;
            if (is_array($state) && ($state['window'] ?? 0) === $windowStart) {
                $count = (int) ($state['count'] ?? 0);
            }

            $count++;
            if ($count > $this->maxRequests) {
                throw ApiException::tooManyRequests('Rate limit exceeded. Please retry later.');
            }

            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, (string) json_encode(['window' => $windowStart, 'count' => $count]));
            fflush($fp);
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }
}
