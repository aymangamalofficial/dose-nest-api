<?php

declare(strict_types=1);

namespace DoseNest\Support;

/**
 * Consistent HTTP response builder and sender (JSON by default, HTML when requested).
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
        public readonly array $headers = [],
        public readonly ?string $rawBody = null,
        public readonly string $contentType = 'application/json; charset=utf-8'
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
     * Build an HTML response (used by the web documentation portal).
     *
     * @param array<string, string> $headers
     */
    public static function html(string $html, int $statusCode = 200, array $headers = []): self
    {
        return new self($statusCode, [], $headers, $html, 'text/html; charset=utf-8');
    }

    /**
     * Emit HTTP status, headers, and body to SAPI output.
     */
    public function send(): void
    {
        http_response_code($this->statusCode);
        header("Content-Type: {$this->contentType}");
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');

        foreach ($this->headers as $name => $value) {
            header("{$name}: {$value}");
        }

        if ($this->rawBody !== null) {
            echo $this->rawBody;
            return;
        }

        echo json_encode($this->payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
