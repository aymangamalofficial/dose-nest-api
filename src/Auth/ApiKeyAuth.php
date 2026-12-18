<?php

declare(strict_types=1);

namespace DoseNest\Auth;

use DoseNest\Exceptions\ApiException;
use DoseNest\Support\Request;

/**
 * Reusable API Key authentication and scope authorization middleware.
 *
 * Uses SHA-256 digests and constant-time hash_equals() comparisons so plain keys
 * are never stored in runtime auth state or logged.
 */
final class ApiKeyAuth
{
    public const SCOPE_APP = 'app';
    public const SCOPE_DEVICE = 'device';

    public function __construct(
        private readonly string $appKeyHash,
        private readonly string $deviceKeyHash
    ) {
    }

    /**
     * Authenticate the request via X-API-KEY and enforce the required endpoint scope.
     *
     * @return string Authenticated scope ('app' or 'device')
     */
    public function authenticate(Request $request, string $requiredScope): string
    {
        if ($this->appKeyHash === '' || $this->deviceKeyHash === '') {
            throw new ApiException(500, 'Server API key configuration is incomplete.');
        }

        $providedKey = $request->header('X-API-KEY');
        if ($providedKey === null || trim($providedKey) === '') {
            throw ApiException::unauthorized('Missing X-API-KEY header.');
        }

        $providedHash = hash('sha256', trim($providedKey));

        $isApp = hash_equals($this->appKeyHash, $providedHash);
        $isDevice = hash_equals($this->deviceKeyHash, $providedHash);

        // Evaluate both before branching to avoid leaking which key failed
        if (!$isApp && !$isDevice) {
            throw ApiException::unauthorized('Invalid API key.');
        }

        $actualScope = $isApp ? self::SCOPE_APP : self::SCOPE_DEVICE;
        if ($actualScope !== $requiredScope) {
            throw ApiException::forbidden('API key is not authorized to access this resource.');
        }

        return $actualScope;
    }
}
