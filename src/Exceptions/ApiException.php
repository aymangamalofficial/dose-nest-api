<?php

declare(strict_types=1);

namespace DoseNest\Exceptions;

use RuntimeException;

/**
 * HTTP-aware exception rendered as a structured JSON error response.
 */
final class ApiException extends RuntimeException
{
    /**
     * @param array<string, mixed> $errors
     */
    public function __construct(
        public readonly int $statusCode,
        string $message,
        public readonly array $errors = []
    ) {
        parent::__construct($message, $statusCode);
    }

    /**
     * @param array<string, mixed> $errors
     */
    public static function badRequest(string $message = 'Bad request', array $errors = []): self
    {
        return new self(400, $message, $errors);
    }

    public static function unauthorized(string $message = 'Unauthorized'): self
    {
        return new self(401, $message);
    }

    public static function forbidden(string $message = 'Forbidden'): self
    {
        return new self(403, $message);
    }

    public static function notFound(string $message = 'Resource not found'): self
    {
        return new self(404, $message);
    }

    public static function methodNotAllowed(string $message = 'Method not allowed'): self
    {
        return new self(405, $message);
    }

    /**
     * @param array<string, mixed> $errors
     */
    public static function conflict(string $message = 'Resource conflict', array $errors = []): self
    {
        return new self(409, $message, $errors);
    }

    /**
     * @param array<string, mixed> $errors
     */
    public static function validation(array $errors, string $message = 'Validation failed'): self
    {
        return new self(422, $message, $errors);
    }

    public static function tooManyRequests(string $message = 'Too many requests'): self
    {
        return new self(429, $message);
    }
}
