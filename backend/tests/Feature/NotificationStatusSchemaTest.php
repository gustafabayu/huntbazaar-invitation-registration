<?php

namespace Tests\Feature;

use Database\Seeders\NotificationStatusSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class NotificationStatusSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_notification_status_table_has_expected_columns(): void
    {
        $this->assertTrue(Schema::hasColumns('notification_statuses', [
            'id', 'code', 'label', 'description', 'created_at', 'updated_at',
        ]));
    }

    public function test_notification_status_codes_are_unique(): void
    {
        $this->insertStatus('SCHEDULED');

        $this->assertQueryFails(fn () => $this->insertStatus('SCHEDULED'));
    }

    public function test_seeder_creates_the_prd_notification_statuses(): void
    {
        $this->seed(NotificationStatusSeeder::class);

        $statuses = DB::table('notification_statuses')->orderBy('id')->get();

        $this->assertSame(
            ['SCHEDULED', 'PROCESSING', 'SENT', 'RETRYING', 'FAILED'],
            $statuses->pluck('code')->all(),
        );
    }

    public function test_seeder_is_idempotent(): void
    {
        $this->seed(NotificationStatusSeeder::class);
        $this->seed(NotificationStatusSeeder::class);

        $this->assertSame(5, DB::table('notification_statuses')->count());
        $this->assertSame(
            1,
            DB::table('notification_statuses')->where('code', 'SCHEDULED')->count(),
        );
    }

    private function insertStatus(string $code): void
    {
        DB::table('notification_statuses')->insert([
            'code' => $code,
            'label' => 'Status',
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
