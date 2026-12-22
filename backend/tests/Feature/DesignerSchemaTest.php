<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DesignerSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_designer_table_has_expected_columns_and_indexes(): void
    {
        $this->assertTrue(Schema::hasColumns('designers', [
            'id', 'name', 'normalized_name', 'slug', 'source_name',
            'source_url', 'source_synced_at', 'is_active', 'created_at', 'updated_at',
        ]));
        $this->assertTrue(Schema::hasIndex('designers', ['normalized_name']));
        $this->assertTrue(Schema::hasIndex('designers', ['slug'], 'unique'));
        $this->assertTrue(Schema::hasIndex('designers', ['is_active']));
    }

    public function test_designer_requires_name_and_source_metadata(): void
    {
        $this->assertQueryFails(fn () => DB::table('designers')->insert([
            'normalized_name' => 'huntstreet',
            'source_url' => 'https://example.com/designers',
            'source_synced_at' => now(),
        ]));

        $this->assertQueryFails(fn () => DB::table('designers')->insert([
            'name' => 'HuntStreet',
            'normalized_name' => 'huntstreet',
            'source_synced_at' => now(),
        ]));
    }

    public function test_designer_defaults_source_name_and_active_flag(): void
    {
        $this->insertDesigner('HuntStreet');

        $designer = DB::table('designers')->first();

        $this->assertSame('HuntStreet', $designer->source_name);
        $this->assertTrue((bool) $designer->is_active);
        $this->assertNull($designer->slug);
    }

    public function test_slug_source_key_is_unique_while_normalized_name_can_repeat(): void
    {
        $this->insertDesigner('HuntStreet', 'hunt');
        $this->insertDesigner('HuntStreet', 'hunt-street');

        $this->assertSame(2, DB::table('designers')->count());

        $this->assertQueryFails(fn () => $this->insertDesigner('Other Name', 'hunt'));
    }

    private function insertDesigner(string $normalizedName, ?string $slug = null): void
    {
        DB::table('designers')->insert([
            'name' => $normalizedName,
            'normalized_name' => $normalizedName,
            'slug' => $slug,
            'source_url' => 'https://example.com/designers',
            'source_synced_at' => now(),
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
