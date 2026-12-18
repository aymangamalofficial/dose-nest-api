<?php

declare(strict_types=1);

namespace DoseNest\Support;

use DoseNest\Exceptions\ApiException;

/**
 * Input validation and normalization helpers shared across controllers and services.
 */
final class Validator
{
    private const WEEKDAY_NAMES = [
        'MON' => 1, 'MONDAY' => 1,
        'TUE' => 2, 'TUESDAY' => 2,
        'WED' => 3, 'WEDNESDAY' => 3,
        'THU' => 4, 'THURSDAY' => 4,
        'FRI' => 5, 'FRIDAY' => 5,
        'SAT' => 6, 'SATURDAY' => 6,
        'SUN' => 7, 'SUNDAY' => 7,
    ];

    /**
     * Validate a required non-empty string field.
     *
     * @param array<string, mixed> $data
     * @param array<string, list<string>> $errors
     */
    public static function requireString(
        array $data,
        string $field,
        array &$errors,
        int $maxLength = 255
    ): ?string {
        if (!array_key_exists($field, $data) || !is_string($data[$field])) {
            $errors[$field][] = "{$field} is required and must be a string.";
            return null;
        }

        $value = trim($data[$field]);
        if ($value === '') {
            $errors[$field][] = "{$field} must not be empty.";
            return null;
        }

        if (mb_strlen($value) > $maxLength) {
            $errors[$field][] = "{$field} must not exceed {$maxLength} characters.";
            return null;
        }

        return $value;
    }

    /**
     * Validate an optional nullable string field.
     *
     * @param array<string, mixed> $data
     * @param array<string, list<string>> $errors
     */
    public static function optionalString(
        array $data,
        string $field,
        array &$errors,
        int $maxLength = 1000
    ): ?string {
        if (!array_key_exists($field, $data) || $data[$field] === null) {
            return null;
        }

        if (!is_string($data[$field])) {
            $errors[$field][] = "{$field} must be a string or null.";
            return null;
        }

        $value = trim($data[$field]);
        if ($value === '') {
            return null;
        }

        if (mb_strlen($value) > $maxLength) {
            $errors[$field][] = "{$field} must not exceed {$maxLength} characters.";
            return null;
        }

        return $value;
    }

    /**
     * Validate a positive integer (> 0).
     *
     * @param array<string, mixed> $data
     * @param array<string, list<string>> $errors
     */
    public static function requireInt(
        array $data,
        string $field,
        array &$errors,
        int $min = 1,
        ?int $max = null
    ): ?int {
        if (!array_key_exists($field, $data)) {
            $errors[$field][] = "{$field} is required.";
            return null;
        }

        $raw = $data[$field];
        if (is_bool($raw) || filter_var($raw, FILTER_VALIDATE_INT) === false) {
            $errors[$field][] = "{$field} must be an integer.";
            return null;
        }

        $val = (int) $raw;
        if ($val < $min) {
            $errors[$field][] = "{$field} must be at least {$min}.";
            return null;
        }

        if ($max !== null && $val > $max) {
            $errors[$field][] = "{$field} must be at most {$max}.";
            return null;
        }

        return $val;
    }

    /**
     * Validate a boolean-like field (bool or 0/1).
     *
     * @param array<string, mixed> $data
     * @param array<string, list<string>> $errors
     */
    public static function optionalBool(
        array $data,
        string $field,
        array &$errors,
        bool $default = true
    ): bool {
        if (!array_key_exists($field, $data)) {
            return $default;
        }

        $raw = $data[$field];
        if (is_bool($raw)) {
            return $raw;
        }
        if ($raw === 1 || $raw === '1' || $raw === 'true') {
            return true;
        }
        if ($raw === 0 || $raw === '0' || $raw === 'false') {
            return false;
        }

        $errors[$field][] = "{$field} must be a boolean.";
        return $default;
    }

    /**
     * Validate a calendar date in YYYY-MM-DD format.
     *
     * @param array<string, mixed> $data
     * @param array<string, list<string>> $errors
     */
    public static function requireDate(array $data, string $field, array &$errors): ?string
    {
        $val = self::requireString($data, $field, $errors, 10);
        if ($val === null) {
            return null;
        }

        if (!self::isValidDate($val)) {
            $errors[$field][] = "{$field} must be a valid date in YYYY-MM-DD format.";
            return null;
        }

        return $val;
    }

    public static function isValidDate(string $value): bool
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return false;
        }

        [$year, $month, $day] = array_map('intval', explode('-', $value));
        return checkdate($month, $day, $year);
    }

    /**
     * Validate 24-hour time (HH:MM or HH:MM:SS) and normalize to HH:MM.
     *
     * @param array<string, mixed> $data
     * @param array<string, list<string>> $errors
     */
    public static function requireTime(array $data, string $field, array &$errors): ?string
    {
        $val = self::requireString($data, $field, $errors, 8);
        if ($val === null) {
            return null;
        }

        if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/', $val)) {
            $errors[$field][] = "{$field} must be a valid 24-hour time in HH:MM format.";
            return null;
        }

        return substr($val, 0, 5);
    }

    /**
     * Validate and normalize days_of_week into canonical comma-separated ISO weekday numbers (1=Mon..7=Sun).
     * Accepts array of ints/names or comma-separated string (e.g., [1,3,5] or "1,3,5" or "MON,WED").
     *
     * @param array<string, mixed> $data
     * @param array<string, list<string>> $errors
     */
    public static function parseDaysOfWeek(
        array $data,
        string $field,
        array &$errors,
        string $default = '1,2,3,4,5,6,7'
    ): string {
        if (!array_key_exists($field, $data) || $data[$field] === null) {
            return $default;
        }

        $raw = $data[$field];
        $tokens = [];
        if (is_array($raw)) {
            $tokens = $raw;
        } elseif (is_string($raw)) {
            $trimmed = trim($raw);
            if ($trimmed === '') {
                $errors[$field][] = "{$field} must contain at least one weekday (1-7).";
                return $default;
            }
            $tokens = array_map('trim', explode(',', $trimmed));
        } else {
            $errors[$field][] = "{$field} must be an array of integers (1-7) or comma-separated string.";
            return $default;
        }

        if ($tokens === []) {
            $errors[$field][] = "{$field} must contain at least one weekday (1-7).";
            return $default;
        }

        $days = [];
        foreach ($tokens as $token) {
            if (is_int($token) || (is_string($token) && ctype_digit($token))) {
                $num = (int) $token;
                if ($num < 1 || $num > 7) {
                    $errors[$field][] = "Invalid weekday number '{$token}'. Allowed values: 1 (Mon) to 7 (Sun).";
                    return $default;
                }
                $days[$num] = $num;
            } elseif (is_string($token)) {
                $upper = strtoupper(trim($token));
                if (!isset(self::WEEKDAY_NAMES[$upper])) {
                    $errors[$field][] = "Invalid weekday value '{$token}'. Allowed values: 1-7 or MON-SUN.";
                    return $default;
                }
                $num = self::WEEKDAY_NAMES[$upper];
                $days[$num] = $num;
            } else {
                $errors[$field][] = "{$field} contains an invalid weekday entry.";
                return $default;
            }
        }

        ksort($days);
        return implode(',', array_values($days));
    }

    /**
     * Convert stored canonical days_of_week CSV into list of integers.
     *
     * @return list<int>
     */
    public static function daysStringToArray(string $daysCsv): array
    {
        if (trim($daysCsv) === '') {
            return [];
        }

        return array_values(array_map('intval', explode(',', $daysCsv)));
    }

    /**
     * Validate value is in allowed enum list.
     *
     * @param array<string, mixed> $data
     * @param list<string> $allowed
     * @param array<string, list<string>> $errors
     */
    public static function requireEnum(
        array $data,
        string $field,
        array $allowed,
        array &$errors,
        bool $uppercase = false
    ): ?string {
        $val = self::requireString($data, $field, $errors, 50);
        if ($val === null) {
            return null;
        }

        if ($uppercase) {
            $val = strtoupper($val);
        }

        if (!in_array($val, $allowed, true)) {
            $errors[$field][] = "{$field} must be one of: " . implode(', ', $allowed) . '.';
            return null;
        }

        return $val;
    }

    /**
     * Throw ApiException::validation if $errors is non-empty.
     *
     * @param array<string, list<string>> $errors
     */
    public static function assertNoErrors(array $errors): void
    {
        if ($errors !== []) {
            throw ApiException::validation($errors);
        }
    }
}
