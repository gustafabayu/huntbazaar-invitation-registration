<?php

namespace Tests\Unit;

use App\Http\Requests\Invitee\StoreRegistrationRequest;
use App\Models\Designer;
use App\Models\GenderOption;
use Carbon\Carbon;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StoreRegistrationRequestTest extends TestCase
{
    use RefreshDatabase;

    private int $activeGenderId;

    private int $inactiveGenderId;

    private int $activeDesignerId;

    private int $inactiveDesignerId;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-16T10:00:00+07:00'));

        $this->activeGenderId = GenderOption::create([
            'code' => 'ACTIVE_OPT',
            'label' => 'Active Option',
            'is_active' => true,
            'display_order' => 1,
        ])->id;

        $this->inactiveGenderId = GenderOption::create([
            'code' => 'INACTIVE_OPT',
            'label' => 'Inactive Option',
            'is_active' => false,
            'display_order' => 2,
        ])->id;

        $this->activeDesignerId = Designer::create([
            'name' => 'Active Designer',
            'normalized_name' => 'active-designer',
            'slug' => 'active-designer',
            'source_url' => 'https://www.huntstreet.com/designer',
            'source_synced_at' => '2026-12-20T22:36:15+07:00',
            'is_active' => true,
        ])->id;

        $this->inactiveDesignerId = Designer::create([
            'name' => 'Inactive Designer',
            'normalized_name' => 'inactive-designer',
            'slug' => 'inactive-designer',
            'source_url' => 'https://www.huntstreet.com/designer',
            'source_synced_at' => '2026-12-20T22:36:15+07:00',
            'is_active' => false,
        ])->id;
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_valid_registration_passes_validation(): void
    {
        $validator = $this->validate([
            'full_name' => '  Trần Anh Đức  ',
            'birth_date' => '1995-05-21',
            'gender_option_id' => $this->activeGenderId,
            'designers' => [$this->activeDesignerId],
        ]);

        $this->assertFalse($validator->fails());
    }

    public function test_multiple_active_designers_pass_validation(): void
    {
        $second = Designer::create([
            'name' => 'Second Designer',
            'normalized_name' => 'second-designer',
            'slug' => 'second-designer',
            'source_url' => 'https://www.huntstreet.com/designer',
            'source_synced_at' => '2026-12-20T22:36:15+07:00',
            'is_active' => true,
        ])->id;

        $validator = $this->validate([
            'full_name' => 'Ada Lovelace',
            'birth_date' => '1815-12-10',
            'gender_option_id' => $this->activeGenderId,
            'designers' => [$this->activeDesignerId, $second],
        ]);

        $this->assertFalse($validator->fails());
    }

    public function test_full_name_is_required(): void
    {
        $validator = $this->validate([
            'birth_date' => '1995-05-21',
            'gender_option_id' => $this->activeGenderId,
            'designers' => [$this->activeDesignerId],
        ]);

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('full_name', $validator->failed());
    }

    public function test_full_name_is_trimmed_and_whitespace_only_fails(): void
    {
        $validator = $this->validate([
            'full_name' => '   ',
            'birth_date' => '1995-05-21',
            'gender_option_id' => $this->activeGenderId,
            'designers' => [$this->activeDesignerId],
        ]);

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('full_name', $validator->failed());
    }

    public function test_full_name_has_maximum_length(): void
    {
        $validator = $this->validate([
            'full_name' => str_repeat('a', 256),
            'birth_date' => '1995-05-21',
            'gender_option_id' => $this->activeGenderId,
            'designers' => [$this->activeDesignerId],
        ]);

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('full_name', $validator->failed());
    }

    public function test_full_name_accepts_unicode(): void
    {
        $validator = $this->validate([
            'full_name' => 'Hermès Van Gogh',
            'birth_date' => '1995-05-21',
            'gender_option_id' => $this->activeGenderId,
            'designers' => [$this->activeDesignerId],
        ]);

        $this->assertFalse($validator->fails());
    }

    public function test_birth_date_is_required(): void
    {
        $validator = $this->validate([
            'full_name' => 'Ada Lovelace',
            'gender_option_id' => $this->activeGenderId,
            'designers' => [$this->activeDesignerId],
        ]);

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('birth_date', $validator->failed());
    }

    public function test_future_birth_date_is_rejected(): void
    {
        $validator = $this->validate([
            'full_name' => 'Ada Lovelace',
            'birth_date' => '2026-12-17',
            'gender_option_id' => $this->activeGenderId,
            'designers' => [$this->activeDesignerId],
        ]);

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('birth_date', $validator->failed());
    }

    public function test_birth_date_today_is_accepted(): void
    {
        $validator = $this->validate([
            'full_name' => 'Ada Lovelace',
            'birth_date' => '2026-12-16',
            'gender_option_id' => $this->activeGenderId,
            'designers' => [$this->activeDesignerId],
        ]);

        $this->assertFalse($validator->fails());
    }

    public function test_invalid_birth_date_format_is_rejected(): void
    {
        $validator = $this->validate([
            'full_name' => 'Ada Lovelace',
            'birth_date' => 'not-a-date',
            'gender_option_id' => $this->activeGenderId,
            'designers' => [$this->activeDesignerId],
        ]);

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('birth_date', $validator->failed());
    }

    public function test_gender_option_id_is_required(): void
    {
        $validator = $this->validate([
            'full_name' => 'Ada Lovelace',
            'birth_date' => '1995-05-21',
            'designers' => [$this->activeDesignerId],
        ]);

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('gender_option_id', $validator->failed());
    }

    public function test_inactive_gender_option_is_rejected(): void
    {
        $validator = $this->validate([
            'full_name' => 'Ada Lovelace',
            'birth_date' => '1995-05-21',
            'gender_option_id' => $this->inactiveGenderId,
            'designers' => [$this->activeDesignerId],
        ]);

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('gender_option_id', $validator->failed());
    }

    public function test_unknown_gender_option_is_rejected(): void
    {
        $validator = $this->validate([
            'full_name' => 'Ada Lovelace',
            'birth_date' => '1995-05-21',
            'gender_option_id' => 999999,
            'designers' => [$this->activeDesignerId],
        ]);

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('gender_option_id', $validator->failed());
    }

    public function test_designers_is_required(): void
    {
        $validator = $this->validate([
            'full_name' => 'Ada Lovelace',
            'birth_date' => '1995-05-21',
            'gender_option_id' => $this->activeGenderId,
        ]);

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('designers', $validator->failed());
    }

    public function test_empty_designers_array_is_rejected(): void
    {
        $validator = $this->validate([
            'full_name' => 'Ada Lovelace',
            'birth_date' => '1995-05-21',
            'gender_option_id' => $this->activeGenderId,
            'designers' => [],
        ]);

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('designers', $validator->failed());
    }

    public function test_inactive_designer_is_rejected(): void
    {
        $validator = $this->validate([
            'full_name' => 'Ada Lovelace',
            'birth_date' => '1995-05-21',
            'gender_option_id' => $this->activeGenderId,
            'designers' => [$this->inactiveDesignerId],
        ]);

        $this->assertTrue($validator->fails());
        $failed = $validator->failed();
        $designerKeys = array_filter(array_keys($failed), fn (string $k): bool => str_starts_with($k, 'designers'));
        $this->assertNotEmpty($designerKeys);
    }

    public function test_unknown_designer_is_rejected(): void
    {
        $validator = $this->validate([
            'full_name' => 'Ada Lovelace',
            'birth_date' => '1995-05-21',
            'gender_option_id' => $this->activeGenderId,
            'designers' => [999999],
        ]);

        $this->assertTrue($validator->fails());
        $failed = $validator->failed();
        $designerKeys = array_filter(array_keys($failed), fn (string $k): bool => str_starts_with($k, 'designers'));
        $this->assertNotEmpty($designerKeys);
    }

    private function validate(array $data): Validator
    {
        $request = new StoreRegistrationRequest;
        $request->setContainer(app());
        $request->setMethod('POST');
        $request->request->add($data);

        $method = new \ReflectionMethod($request, 'getValidatorInstance');
        $method->setAccessible(true);

        return $method->invoke($request);
    }
}
