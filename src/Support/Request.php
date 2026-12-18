<?php

declare(strict_types=1);

namespace DoseNest\Support;

use DoseNest\Exceptions\ApiException;

/**
 * Immutable HTTP request representation supporting both SAPI execution and in-process tests.
 */
final class Request
{
    /** @var array<string, string> */
    private array $headers;

    /** @var array<string, mixed>|null */
    private ?array $parsedJson = null;

    private bool $jsonParsed = false;

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed> $query
     */
    public function __construct(
        private readonly string $method,
        private readonly string $path,
        array $headers = [],
        private readonly array $query = [],
        private readonly string $rawBody = '',
        private readonly string $clientIp = '127.0.0.1'
    ) {
        $normalized = [];
        foreach ($headers as $name => $value) {
            $normalized[strtolower((string) $name)] = (string) $value;
        }
        $this->headers = $normalized;
    }

    /**
     * Build a Request from PHP superglobals.
     */
    public static function fromGlobals(): self
    {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $uri = $_SERVER['REQUEST_URI'] ?? '/';
        $path = parse_url($uri, PHP_URL_PATH);
        $path = is_string($path) ? $path : '/';

        // Strip script directory prefix if hosted in a subdirectory (e.g., Apache /Dose Nest API/public)
        $scriptName = $_SERVER['SCRIPT_NAME'] ?? '';
        $scriptDir = str_replace('\\', '/', dirname($scriptName));
        if ($scriptDir !== '/' && $scriptDir !== '.' && str_starts_with($path, $scriptDir)) {
            $path = substr($path, strlen($scriptDir));
        }
        if ($path === '' || $path[0] !== '/') {
            $path = '/' . $path;
        }
        if ($path !== '/' && str_ends_with($path, '/')) {
            $path = rtrim($path, '/');
        }

        $headers = [];
        if (function_exists('getallheaders')) {
            $rawHeaders = getallheaders();
            if (is_array($rawHeaders)) {
                foreach ($rawHeaders as $key => $val) {
                    $headers[strtolower((string) $key)] = (string) $val;
                }
            }
        }

        foreach ($_SERVER as $key => $val) {
            if (str_starts_with($key, 'HTTP_')) {
                $headerName = strtolower(str_replace('_', '-', substr($key, 5)));
                $headers[$headerName] = (string) $val;
            } elseif (str_starts_with($key, 'REDIRECT_HTTP_')) {
                $headerName = strtolower(str_replace('_', '-', substr($key, 14)));
                $headers[$headerName] ??= (string) $val;
            }
        }

        $rawBody = file_get_contents('php://input');
        $clientIp = (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');

        return new self(
            $method,
            $path,
            $headers,
            $_GET,
            $rawBody === false ? '' : $rawBody,
            $clientIp
        );
    }

    public function method(): string
    {
        return $this->method;
    }

    public function path(): string
    {
        return $this->path;
    }

    public function header(string $name, ?string $default = null): ?string
    {
        $key = strtolower($name);
        return $this->headers[$key] ?? $default;
    }

    /**
     * @return array<string, mixed>
     */
    public function query(): array
    {
        return $this->query;
    }

    public function queryParam(string $name, ?string $default = null): ?string
    {
        if (!array_key_exists($name, $this->query)) {
            return $default;
        }
        $val = $this->query[$name];
        return is_scalar($val) ? trim((string) $val) : $default;
    }

    public function clientIp(): string
    {
        return $this->clientIp;
    }

    /**
     * Decode JSON request body as an associative array.
     *
     * @return array<string, mixed>
     */
    public function json(): array
    {
        if ($this->jsonParsed) {
            return $this->parsedJson ?? [];
        }

        $trimmed = trim($this->rawBody);
        if ($trimmed === '') {
            $this->jsonParsed = true;
            $this->parsedJson = [];
            return [];
        }

        $decoded = json_decode($trimmed, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
            throw ApiException::badRequest('Invalid JSON request body.', [
                'body' => ['Request body must be a valid JSON object.'],
            ]);
        }

        $this->jsonParsed = true;
        $this->parsedJson = $decoded;

        return $this->parsedJson;
    }
}
