<?php

declare(strict_types=1);

namespace DoseNest\Support;

/**
 * Consistent JSON HTTP response builder and sender.
 */
final class Response
{
    /**
     * @param array<string, mixed> $payload
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly int $statusCode,
        public readonly array $payload,
        public readonly array $headers = []
    ) {
    }

    /**
     * @param array<string, mixed>|list<mixed> $data
     * @param array<string, string> $headers
     */
    public static function success(
        array $data = [],
        string $message = 'Operation completed successfully',
        int $statusCode = 200,
        array $headers = []
    ): self {
        return new self($statusCode, [
            'success' => true,
            'message' => $message,
            'data' => $data,
        ], $headers);
    }

    /**
     * @param array<string, mixed> $errors
     * @param array<string, string> $headers
     */
    public static function error(
        string $message,
        int $statusCode = 400,
        array $errors = [],
        array $headers = []
    ): self {
        $payload = [
            'success' => false,
            'message' => $message,
        ];
        if ($errors !== []) {
            $payload['errors'] = $errors;
        }

        return new self($statusCode, $payload, $headers);
    }

    /**
     * Emit HTTP status, headers, and JSON body to SAPI output.
     */
    public function send(): void
    {
        http_response_code($this->statusCode);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');

        foreach ($this->headers as $name => $value) {
            header("{$name}: {$value}");
        }

        echo json_encode($this->payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
