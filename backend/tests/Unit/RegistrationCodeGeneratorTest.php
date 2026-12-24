<?php

namespace Tests\Unit;

use App\Services\RegistrationCodeGenerator;
use Carbon\Carbon;
use Tests\TestCase;

class RegistrationCodeGeneratorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-16T10:00:00+07:00'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_generates_code_matching_hbz_26_format(): void
    {
        $generator = new RegistrationCodeGenerator;

        $code = $generator->generate();

        $this->assertMatchesRegularExpression('/^HBZ-26-[A-Z0-9]{6}$/', $code);
    }

    public function test_generates_unique_codes_across_calls(): void
    {
        $generator = new RegistrationCodeGenerator;

        $codes = [];
        for ($i = 0; $i < 1000; $i++) {
            $codes[] = $generator->generate();
        }

        $this->assertSame(count($codes), count(array_unique($codes)));
    }

    public function test_uses_configured_prefix_and_length(): void
    {
        config([
            'huntbazaar.registration.code.prefix' => 'XYZ',
            'huntbazaar.registration.code.random_length' => 4,
        ]);

        $generator = new RegistrationCodeGenerator;

        $code = $generator->generate();

        $this->assertMatchesRegularExpression('/^XYZ-26-[A-Z0-9]{4}$/', $code);
    }
}
