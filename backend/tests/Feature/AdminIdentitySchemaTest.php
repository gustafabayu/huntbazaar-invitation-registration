<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AdminIdentitySchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_identity_tables_have_expected_columns(): void
    {
        $this->assertTrue(Schema::hasColumns('roles', ['id', 'code', 'name', 'description', 'created_at', 'updated_at']));
        $this->assertTrue(Schema::hasColumns('user_statuses', ['id', 'code', 'label', 'created_at', 'updated_at']));
        $this->assertTrue(Schema::hasColumns('users', [
            'email', 'email_normalized', 'password', 'role_id', 'status_id', 'last_login_at',
        ]));
    }

    public function test_role_codes_are_unique(): void
    {
        $this->createRole('ADMIN');

        $this->assertQueryFails(fn () => $this->createRole('ADMIN'));
    }

    public function test_user_status_codes_are_unique(): void
    {
        $this->createStatus('ACTIVE');

        $this->assertQueryFails(fn () => $this->createStatus('ACTIVE'));
    }

    public function test_normalized_email_is_unique(): void
    {
        [$roleId, $statusId] = $this->createLookups();
        $this->createAdmin($roleId, $statusId, 'admin@example.com');

        $this->assertQueryFails(fn () => $this->createAdmin($roleId, $statusId, 'admin@example.com', 'second@example.com'));
    }

    public function test_admin_requires_role(): void
    {
        $statusId = $this->createStatus('ACTIVE');

        $this->assertQueryFails(fn () => DB::table('users')->insert([
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'email_normalized' => 'admin@example.com',
            'password' => 'hashed-value',
            'status_id' => $statusId,
        ]));
    }

    public function test_admin_requires_status(): void
    {
        $roleId = $this->createRole('ADMIN');

        $this->assertQueryFails(fn () => DB::table('users')->insert([
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'email_normalized' => 'admin@example.com',
            'password' => 'hashed-value',
            'role_id' => $roleId,
        ]));
    }

    public function test_role_in_use_cannot_be_deleted(): void
    {
        [$roleId, $statusId] = $this->createLookups();
        $this->createAdmin($roleId, $statusId);

        $this->assertQueryFails(fn () => DB::table('roles')->where('id', $roleId)->delete());
    }

    public function test_status_in_use_cannot_be_deleted(): void
    {
        [$roleId, $statusId] = $this->createLookups();
        $this->createAdmin($roleId, $statusId);

        $this->assertQueryFails(fn () => DB::table('user_statuses')->where('id', $statusId)->delete());
    }

    private function createRole(string $code): int
    {
        return DB::table('roles')->insertGetId([
            'code' => $code,
            'name' => 'Administrator',
        ]);
    }

    private function createStatus(string $code): int
    {
        return DB::table('user_statuses')->insertGetId([
            'code' => $code,
            'label' => 'Active',
        ]);
    }

    /**
     * @return array{int, int}
     */
    private function createLookups(): array
    {
        return [$this->createRole('ADMIN'), $this->createStatus('ACTIVE')];
    }

    private function createAdmin(int $roleId, int $statusId, string $email = 'admin@example.com', ?string $normalized = null): int
    {
        return DB::table('users')->insertGetId([
            'name' => 'Admin',
            'email' => $email,
            'email_normalized' => $normalized ?? $email,
            'password' => 'hashed-value',
            'role_id' => $roleId,
            'status_id' => $statusId,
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
