<?php

namespace Tests\Unit;

use App\Support\RegistrationDeadline;
use Carbon\CarbonImmutable;
use RuntimeException;
use Tests\TestCase;

class RegistrationDeadlineTest extends TestCase
{
    public function test_resolves_one_calendar_month_from_receipt(): void
    {
        config([
            'huntbazaar.deadline.override_at' => null,
            'huntbazaar.deadline.technical_test_received_at' => '2026-11-15T10:31:27+07:00',
            'huntbazaar.deadline.timezone' => 'Asia/Jakarta',
        ]);

        $deadline = RegistrationDeadline::resolve();

        $this->assertInstanceOf(CarbonImmutable::class, $deadline);
        $this->assertSame('2026-12-15T10:31:27+07:00', $deadline->toIso8601String());
    }

    public function test_uses_override_when_configured(): void
    {
        config([
            'huntbazaar.deadline.override_at' => '2026-12-01T00:00:00+07:00',
            'huntbazaar.deadline.technical_test_received_at' => '2026-11-15T10:31:27+07:00',
            'huntbazaar.deadline.timezone' => 'Asia/Jakarta',
        ]);

        $this->assertSame(
            '2026-12-01T00:00:00+07:00',
            RegistrationDeadline::resolve()->toIso8601String(),
        );
    }

    public function test_missing_configuration_throws(): void
    {
        config([
            'huntbazaar.deadline.override_at' => null,
            'huntbazaar.deadline.technical_test_received_at' => null,
        ]);

        $this->expectException(RuntimeException::class);

        RegistrationDeadline::resolve();
    }
}
