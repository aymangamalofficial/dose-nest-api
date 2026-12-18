<?php

declare(strict_types=1);

namespace DoseNest\Router;

use DoseNest\Auth\ApiKeyAuth;
use DoseNest\Exceptions\ApiException;
use DoseNest\Support\Logger;
use DoseNest\Support\RateLimiter;
use DoseNest\Support\Request;
use DoseNest\Support\Response;
use Throwable;

/**
 * Regex-based REST router with centralized authentication, rate limiting, and error handling.
 */
final class Router
{
    /**
     * @var list<array{
     *     method: string,
     *     pattern: string,
     *     regex: string,
     *     paramNames: list<string>,
     *     scope: ?string,
     *     handler: callable
     * }>
     */
    private array $routes = [];

    public function __construct(
        private readonly ApiKeyAuth $auth,
        private readonly RateLimiter $rateLimiter,
        private readonly Logger $logger,
        private readonly bool $debug = false
    ) {
    }

    public function add(string $method, string $pattern, ?string $scope, callable $handler): void
    {
        $paramNames = [];
        $regex = preg_replace_callback('/\{([a-zA-Z_][a-zA-Z0-9_]*)\}/', static function (array $m) use (&$paramNames): string {
            $paramNames[] = $m[1];
            return '([^/]+)';
        }, $pattern);

        $this->routes[] = [
            'method' => strtoupper($method),
            'pattern' => $pattern,
            'regex' => '#^' . $regex . '$#',
            'paramNames' => $paramNames,
            'scope' => $scope,
            'handler' => $handler,
        ];
    }

    public function dispatch(Request $request): Response
    {
        try {
            $method = $request->method();
            $path = $request->path();

            $allowedMethodsForPath = [];

            foreach ($this->routes as $route) {
                if (!preg_match($route['regex'], $path, $matches)) {
                    continue;
                }

                if ($route['method'] !== $method) {
                    $allowedMethodsForPath[] = $route['method'];
                    continue;
                }

                if ($route['scope'] !== null) {
                    $scope = $this->auth->authenticate($request, $route['scope']);
                    $this->rateLimiter->check($request->clientIp(), $scope);
                } else {
                    $this->rateLimiter->check($request->clientIp(), 'public');
                }

                $params = [];
                foreach ($route['paramNames'] as $idx => $name) {
                    $params[$name] = $matches[$idx + 1] ?? '';
                }

                return ($route['handler'])($request, $params);
            }

            if ($allowedMethodsForPath !== []) {
                $allowed = implode(', ', array_unique($allowedMethodsForPath));
                return Response::error(
                    'Method not allowed for this endpoint.',
                    405,
                    [],
                    ['Allow' => $allowed]
                );
            }

            throw ApiException::notFound('Endpoint not found.');
        } catch (ApiException $e) {
            return Response::error($e->getMessage(), $e->statusCode, $e->errors);
        } catch (Throwable $e) {
            $this->logger->error('Unhandled server exception', [
                'exception' => $e::class,
                'message' => $e->getMessage(),
                'path' => $request->path(),
                'method' => $request->method(),
            ]);

            $errors = $this->debug ? ['exception' => [$e->getMessage()]] : [];
            return Response::error('Internal server error.', 500, $errors);
        }
    }
}
