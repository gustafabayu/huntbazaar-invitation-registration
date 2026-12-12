<?php

namespace Tests\Feature;

use Database\Seeders\InvitationStatusSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class InvitationStatusSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_invitation_status_table_has_expected_columns(): void
    {
        $this->assertTrue(Schema::hasColumns('invitation_statuses', [
            'id', 'code', 'label', 'description', 'is_terminal', 'display_order', 'created_at', 'updated_at',
        ]));
    }

    public function test_invitation_status_codes_are_unique(): void
    {
        $this->insertStatus('SENT');

        $this->assertQueryFails(fn () => $this->insertStatus('SENT'));
    }

    public function test_seeder_creates_the_six_prd_codes(): void
    {
        $this->seed(InvitationStatusSeeder::class);

        $statuses = DB::table('invitation_statuses')->orderBy('display_order')->get();

        $this->assertSame(
            ['PENDING_SEND', 'SENT', 'OPENED', 'REGISTERED', 'EXPIRED', 'REVOKED'],
            $statuses->pluck('code')->all(),
        );
        $this->assertSame(
            [false, false, false, true, true, true],
            $statuses->pluck('is_terminal')->map(fn ($value) => (bool) $value)->all(),
        );
        $this->assertSame([1, 2, 3, 4, 5, 6], $statuses->pluck('display_order')->map(fn ($value) => (int) $value)->all());
    }

    public function test_seeder_is_idempotent(): void
    {
        $this->seed(InvitationStatusSeeder::class);
        $this->seed(InvitationStatusSeeder::class);

        $this->assertSame(6, DB::table('invitation_statuses')->count());
        $this->assertSame(
            1,
            DB::table('invitation_statuses')->where('code', 'REGISTERED')->count(),
        );
    }

    private function insertStatus(string $code): void
    {
        DB::table('invitation_statuses')->insert([
            'code' => $code,
            'label' => 'Status',
            'is_terminal' => false,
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
