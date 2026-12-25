<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * Resolves the approved registration deadline (DEC-002/003): the configured
 * override, or the technical-test receipt instant plus one calendar month.
 */
final class RegistrationDeadline
{
    public static function resolve(): CarbonImmutable
    {
        $timezone = (string) config('huntbazaar.deadline.timezone', 'Asia/Jakarta');

        if (! is_string($timezone) || ! in_array($timezone, timezone_identifiers_list(), true)) {
            throw new RuntimeException('Registration deadline timezone is not configured with a valid timezone identifier.');
        }

        $override = config('huntbazaar.deadline.override_at');
        if (is_string($override) && trim($override) !== '') {
            return self::parseDeadline('override_at', $override, $timezone);
        }

        $received = config('huntbazaar.deadline.technical_test_received_at');
        if (! is_string($received) || trim($received) === '') {
            throw new RuntimeException('Registration deadline is not configured.');
        }

        return self::parseDeadline('technical_test_received_at', $received, $timezone)
            ->setTimezone($timezone)
            ->addMonthNoOverflow();
    }

    private static function parseDeadline(string $key, string $value, string $timezone): CarbonImmutable
    {
        try {
            return CarbonImmutable::parse($value)->setTimezone($timezone);
        } catch (\Exception $e) {
            throw new RuntimeException("Registration deadline {$key} must use the ISO 8601 datetime format.");
        }
    }
}
