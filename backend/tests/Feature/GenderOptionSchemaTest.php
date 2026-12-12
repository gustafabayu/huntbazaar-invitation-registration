<?php

namespace Tests\Feature;

use Database\Seeders\GenderOptionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class GenderOptionSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_gender_option_table_has_expected_columns(): void
    {
        $this->assertTrue(Schema::hasColumns('gender_options', [
            'id', 'code', 'label', 'is_active', 'display_order', 'created_at', 'updated_at',
        ]));
    }

    public function test_gender_option_codes_are_unique(): void
    {
        $this->insertOption('MALE');

        $this->assertQueryFails(fn () => $this->insertOption('MALE'));
    }

    public function test_seeder_creates_the_approved_male_and_female_options(): void
    {
        $this->seed(GenderOptionSeeder::class);

        $options = DB::table('gender_options')->orderBy('display_order')->get();

        $this->assertSame(['MALE', 'FEMALE'], $options->pluck('code')->all());
        $this->assertSame(['Male', 'Female'], $options->pluck('label')->all());
        $this->assertSame([true, true], $options->pluck('is_active')->map(fn ($value) => (bool) $value)->all());
        $this->assertSame([1, 2], $options->pluck('display_order')->map(fn ($value) => (int) $value)->all());
    }

    public function test_seeder_is_idempotent(): void
    {
        $this->seed(GenderOptionSeeder::class);
        $this->seed(GenderOptionSeeder::class);

        $this->assertSame(2, DB::table('gender_options')->count());
    }

    private function insertOption(string $code): void
    {
        DB::table('gender_options')->insert([
            'code' => $code,
            'label' => 'Option',
            'display_order' => 1,
        ]);
    }

    private function assertQueryFails(callable $callback): void
    {
        try {
            $callback();
        } catch (QueryException) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail('Expected the database to reject the statement.');
    }
}
