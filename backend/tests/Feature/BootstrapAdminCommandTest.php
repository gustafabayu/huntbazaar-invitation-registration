<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class BootstrapAdminCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_bootstrap_creates_admin_with_valid_input(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->artisan('huntbazaar:bootstrap-admin', [
            '--name' => 'Admin User',
            '--email' => 'Admin@Example.com',
            '--password' => 'secret-password-123',
        ])
            ->expectsOutput('Admin user created successfully: Admin@Example.com')
            ->assertSuccessful();

        $admin = User::where('email_normalized', 'admin@example.com')->first();

        $this->assertNotNull($admin);
        $this->assertSame('Admin User', $admin->name);
        $this->assertSame('Admin@Example.com', $admin->email);
        $this->assertSame('admin@example.com', $admin->email_normalized);
        $this->assertTrue(Hash::check('secret-password-123', $admin->password));
        $this->assertSame('ADMIN', $admin->role->code);
        $this->assertSame('ACTIVE', $admin->status->code);
    }

    public function test_bootstrap_rejects_duplicate_email(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->artisan('huntbazaar:bootstrap-admin', [
            '--name' => 'First Admin',
            '--email' => 'admin@example.com',
            '--password' => 'password-123',
        ])->assertSuccessful();

        $this->artisan('huntbazaar:bootstrap-admin', [
            '--name' => 'Second Admin',
            '--email' => 'Admin@Example.com',
            '--password' => 'password-456',
        ])
            ->expectsOutput('User with email admin@example.com already exists.')
            ->assertFailed();

        $this->assertSame(1, User::where('email_normalized', 'admin@example.com')->count());
    }

    public function test_bootstrap_rejects_invalid_email(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->artisan('huntbazaar:bootstrap-admin', [
            '--name' => 'Admin',
            '--email' => 'not-an-email',
            '--password' => 'password-123',
        ])
            ->assertFailed();

        $this->assertSame(0, User::count());
    }

    public function test_bootstrap_rejects_short_password(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->artisan('huntbazaar:bootstrap-admin', [
            '--name' => 'Admin',
            '--email' => 'admin@example.com',
            '--password' => 'short',
        ])
            ->assertFailed();

        $this->assertSame(0, User::count());
    }

    public function test_bootstrap_requires_seeded_lookups(): void
    {
        $this->artisan('huntbazaar:bootstrap-admin', [
            '--name' => 'Admin',
            '--email' => 'admin@example.com',
            '--password' => 'password-123',
        ])
            ->expectsOutput('Required lookup data missing. Run migrations and seeders first.')
            ->assertFailed();
    }

    public function test_bootstrap_normalizes_email_case(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->artisan('huntbazaar:bootstrap-admin', [
            '--name' => 'Admin',
            '--email' => 'AdMin@ExAmPlE.CoM',
            '--password' => 'password-123',
        ])->assertSuccessful();

        $admin = User::where('email_normalized', 'admin@example.com')->first();

        $this->assertNotNull($admin);
        $this->assertSame('AdMin@ExAmPlE.CoM', $admin->email);
        $this->assertSame('admin@example.com', $admin->email_normalized);
    }
}
