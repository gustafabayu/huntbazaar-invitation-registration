<?php

namespace Tests\Feature;

use Database\Seeders\EmailDeliveryStatusSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserStatusSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LookupSeedersTest extends TestCase
{
    use RefreshDatabase;

    public function test_role_seeder_creates_prd_roles(): void
    {
        $this->seed(RoleSeeder::class);

        $codes = DB::table('roles')->orderBy('id')->pluck('code')->all();

        $this->assertSame(['INVITEE', 'ADMIN', 'SUPER_ADMIN'], $codes);
    }

    public function test_role_seeder_is_idempotent(): void
    {
        $this->seed(RoleSeeder::class);
        $this->seed(RoleSeeder::class);

        $this->assertSame(3, DB::table('roles')->count());
    }

    public function test_user_status_seeder_creates_prd_statuses(): void
    {
        $this->seed(UserStatusSeeder::class);

        $codes = DB::table('user_statuses')->orderBy('id')->pluck('code')->all();

        $this->assertSame(['ACTIVE', 'DISABLED'], $codes);
    }

    public function test_user_status_seeder_is_idempotent(): void
    {
        $this->seed(UserStatusSeeder::class);
        $this->seed(UserStatusSeeder::class);

        $this->assertSame(2, DB::table('user_statuses')->count());
    }

    public function test_email_delivery_status_seeder_creates_prd_statuses(): void
    {
        $this->seed(EmailDeliveryStatusSeeder::class);

        $codes = DB::table('email_delivery_statuses')->orderBy('id')->pluck('code')->all();

        $this->assertSame(['QUEUED', 'SENDING', 'SENT', 'RETRYING', 'FAILED'], $codes);
    }

    public function test_email_delivery_status_seeder_is_idempotent(): void
    {
        $this->seed(EmailDeliveryStatusSeeder::class);
        $this->seed(EmailDeliveryStatusSeeder::class);

        $this->assertSame(5, DB::table('email_delivery_statuses')->count());
    }

    public function test_database_seeder_runs_all_lookups_idempotently(): void
    {
        $this->seed();
        $this->seed();

        $this->assertSame(3, DB::table('roles')->count());
        $this->assertSame(2, DB::table('user_statuses')->count());
        $this->assertSame(5, DB::table('email_delivery_statuses')->count());
        $this->assertSame(2, DB::table('gender_options')->count());
        $this->assertSame(6, DB::table('invitation_statuses')->count());
        $this->assertSame(5, DB::table('notification_statuses')->count());
    }
}
