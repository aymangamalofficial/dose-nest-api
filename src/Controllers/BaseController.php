<?php

declare(strict_types=1);

namespace DoseNest\Controllers;

use DoseNest\Exceptions\ApiException;

/**
 * Shared request-parsing helpers for HTTP controllers.
 */
abstract class BaseController
{
    protected function parseId(string $raw, string $name = 'id'): int
    {
        if (!ctype_digit($raw) || (int) $raw < 1) {
            throw ApiException::badRequest("Invalid {$name} parameter.");
        }

        return (int) $raw;
    }

    protected function parseOptionalBool(?string $raw, string $name): ?bool
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        $lower = strtolower($raw);
        if (in_array($lower, ['1', 'true'], true)) {
            return true;
        }
        if (in_array($lower, ['0', 'false'], true)) {
            return false;
        }

        throw ApiException::validation([$name => ["{$name} must be true/false or 1/0."]]);
    }

    protected function parseOptionalInt(?string $raw, string $name, int $min = 1, ?int $max = null): ?int
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        if (filter_var($raw, FILTER_VALIDATE_INT) === false) {
            throw ApiException::validation([$name => ["{$name} must be an integer."]]);
        }

        $val = (int) $raw;
        if ($val < $min || ($max !== null && $val > $max)) {
            $range = $max !== null ? "between {$min} and {$max}" : "at least {$min}";
            throw ApiException::validation([$name => ["{$name} must be {$range}."]]);
        }

        return $val;
    }
}
