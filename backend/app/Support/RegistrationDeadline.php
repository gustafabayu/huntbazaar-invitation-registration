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

        $override = config('huntbazaar.deadline.override_at');
        if (is_string($override) && trim($override) !== '') {
            return CarbonImmutable::parse($override)->setTimezone($timezone);
        }

        $received = config('huntbazaar.deadline.technical_test_received_at');
        if (! is_string($received) || trim($received) === '') {
            throw new RuntimeException('Registration deadline is not configured.');
        }

        return CarbonImmutable::parse($received)->setTimezone($timezone)->addMonthNoOverflow();
    }
}
