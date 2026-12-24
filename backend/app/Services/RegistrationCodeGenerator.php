<?php

namespace App\Services;

use Illuminate\Support\Carbon;

/**
 * Generates non-sequential registration codes.
 *
 * Format: {PREFIX}-{SHORT_YEAR}-{RANDOM} (e.g. HBZ-26-A1B2C3).
 * Only produces candidates; uniqueness is enforced by the caller against the
 * registrations.unique registration_code constraint.
 */
class RegistrationCodeGenerator
{
    private const CHARSET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';

    public function generate(): string
    {
        $prefix = (string) config('huntbazaar.registration.code.prefix', 'HBZ');
        $length = (int) config('huntbazaar.registration.code.random_length', 6);
        $year = Carbon::now()->format('y');

        $random = '';
        $charsetLength = strlen(self::CHARSET);
        for ($i = 0; $i < $length; $i++) {
            $random .= self::CHARSET[random_int(0, $charsetLength - 1)];
        }

        return sprintf('%s-%s-%s', $prefix, $year, $random);
    }
}
