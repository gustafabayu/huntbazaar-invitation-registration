<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * Resolves the approved event date/timezone configuration (DEC-001/004).
 * Event date is display-only and never drives the registration deadline.
 */
final class EventConfiguration
{
    public static function timezone(): string
    {
        $timezone = config('huntbazaar.event.timezone');

        if (! is_string($timezone) || ! in_array($timezone, timezone_identifiers_list(), true)) {
            throw new RuntimeException('Event timezone is not configured with a valid timezone identifier.');
        }

        return $timezone;
    }

    public static function date(): ?CarbonImmutable
    {
        $value = config('huntbazaar.event.date');

        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }

        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            throw new RuntimeException('Event date must use the YYYY-MM-DD ISO date format.');
        }

        $date = CarbonImmutable::createFromFormat('!Y-m-d', $value, self::timezone());

        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new RuntimeException('Event date is not a valid calendar date.');
        }

        return $date;
    }

    public static function displayDate(): ?string
    {
        return self::date()?->format('F j, Y');
    }

    public static function isoDate(): ?string
    {
        return self::date()?->format('Y-m-d');
    }
}
