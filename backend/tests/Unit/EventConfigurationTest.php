<?php

namespace Tests\Unit;

use App\Support\EventConfiguration;
use Carbon\CarbonImmutable;
use RuntimeException;
use Tests\TestCase;

class EventConfigurationTest extends TestCase
{
    public function test_reads_configured_event_date_in_event_timezone_and_formats_it(): void
    {
        config([
            'huntbazaar.event.date' => '2026-12-12',
            'huntbazaar.event.timezone' => 'Asia/Jakarta',
        ]);

        $date = EventConfiguration::date();

        $this->assertInstanceOf(CarbonImmutable::class, $date);
        $this->assertSame('2026-12-12', $date->format('Y-m-d'));
        $this->assertSame('Asia/Jakarta', $date->timezoneName);
        $this->assertSame('2026-12-12T00:00:00+07:00', $date->toIso8601String());
        $this->assertSame('December 12, 2026', EventConfiguration::displayDate());
        $this->assertSame('2026-12-12', EventConfiguration::isoDate());
    }

    public function test_missing_or_blank_event_date_returns_null(): void
    {
        config([
            'huntbazaar.event.date' => null,
            'huntbazaar.event.timezone' => 'Asia/Jakarta',
        ]);

        $this->assertNull(EventConfiguration::date());
        $this->assertNull(EventConfiguration::displayDate());
        $this->assertNull(EventConfiguration::isoDate());

        config(['huntbazaar.event.date' => '   ']);

        $this->assertNull(EventConfiguration::date());
    }

    public function test_event_date_follows_configured_timezone(): void
    {
        config([
            'huntbazaar.event.date' => '2026-12-12',
            'huntbazaar.event.timezone' => 'America/New_York',
        ]);

        $date = EventConfiguration::date();

        $this->assertNotNull($date);
        $this->assertSame('America/New_York', $date->timezoneName);
        $this->assertSame('2026-12-12', $date->format('Y-m-d'));
        $this->assertSame('2026-12-12T00:00:00-05:00', $date->toIso8601String());
        $this->assertSame('December 12, 2026', EventConfiguration::displayDate());
    }

    public function test_invalid_event_date_format_throws(): void
    {
        config([
            'huntbazaar.event.date' => '12-12-2026',
            'huntbazaar.event.timezone' => 'Asia/Jakarta',
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Event date must use the YYYY-MM-DD ISO date format.');

        EventConfiguration::date();
    }

    public function test_impossible_calendar_date_throws(): void
    {
        config([
            'huntbazaar.event.date' => '2026-02-31',
            'huntbazaar.event.timezone' => 'Asia/Jakarta',
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Event date is not a valid calendar date.');

        EventConfiguration::date();
    }

    public function test_invalid_event_timezone_throws(): void
    {
        config([
            'huntbazaar.event.date' => '2026-12-12',
            'huntbazaar.event.timezone' => 'Mars/Olympus',
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Event timezone is not configured with a valid timezone identifier.');

        EventConfiguration::date();
    }

    public function test_blank_event_timezone_throws(): void
    {
        config([
            'huntbazaar.event.date' => '2026-12-12',
            'huntbazaar.event.timezone' => '',
        ]);

        $this->expectException(RuntimeException::class);

        EventConfiguration::timezone();
    }
}
