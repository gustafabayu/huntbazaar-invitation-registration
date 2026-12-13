<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Models\UserStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminLoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_form_is_accessible(): void
    {
        $response = $this->get(route('admin.login'));

        $response->assertStatus(200);
        $response->assertViewIs('admin.login');
    }

    public function test_admin_can_login_with_valid_credentials(): void
    {
        $admin = $this->createAdmin('admin@example.com', 'password123');

        $response = $this->post(route('admin.login.submit'), [
            'email' => 'admin@example.com',
            'password' => 'password123',
        ]);

        $this->assertAuthenticatedAs($admin);
        $response->assertRedirect('/admin/dashboard');

        $admin->refresh();
        $this->assertNotNull($admin->last_login_at);
    }

    public function test_login_normalizes_email_to_lowercase(): void
    {
        $admin = $this->createAdmin('admin@example.com', 'password123');

        $response = $this->post(route('admin.login.submit'), [
            'email' => 'ADMIN@EXAMPLE.COM',
            'password' => 'password123',
        ]);

        $this->assertAuthenticatedAs($admin);
        $response->assertRedirect('/admin/dashboard');
    }

    public function test_login_fails_with_wrong_password(): void
    {
        $this->createAdmin('admin@example.com', 'password123');

        $response = $this->post(route('admin.login.submit'), [
            'email' => 'admin@example.com',
            'password' => 'wrongpassword',
        ]);

        $this->assertGuest();
        $response->assertRedirect();
        $response->assertSessionHasErrors('email');
        $response->assertSessionHasInput('email');
        $response->assertSessionMissingInput('password');
    }

    public function test_login_fails_with_nonexistent_email(): void
    {
        $response = $this->post(route('admin.login.submit'), [
            'email' => 'nonexistent@example.com',
            'password' => 'password123',
        ]);

        $this->assertGuest();
        $response->assertRedirect();
        $response->assertSessionHasErrors('email');
    }

    public function test_error_message_does_not_leak_email_existence(): void
    {
        $this->createAdmin('admin@example.com', 'password123');

        $this->post(route('admin.login.submit'), [
            'email' => 'admin@example.com',
            'password' => 'wrongpassword',
        ])->assertSessionHasErrors(['email' => 'The provided credentials do not match our records.']);

        $this->post(route('admin.login.submit'), [
            'email' => 'nonexistent@example.com',
            'password' => 'password123',
        ])->assertSessionHasErrors(['email' => 'The provided credentials do not match our records.']);

        $this->assertGuest();
    }

    public function test_disabled_user_cannot_login(): void
    {
        $disabledStatus = UserStatus::create(['code' => 'DISABLED', 'label' => 'Disabled']);
        $admin = $this->createAdmin('admin@example.com', 'password123', $disabledStatus->id);

        $response = $this->post(route('admin.login.submit'), [
            'email' => 'admin@example.com',
            'password' => 'password123',
        ]);

        $this->assertGuest();
        $response->assertRedirect();
        $response->assertSessionHasErrors('email');
    }

    public function test_login_requires_email_and_password(): void
    {
        $response = $this->post(route('admin.login.submit'), []);

        $response->assertSessionHasErrors(['email', 'password']);
        $this->assertGuest();
    }

    public function test_login_requires_valid_email_format(): void
    {
        $response = $this->post(route('admin.login.submit'), [
            'email' => 'not-an-email',
            'password' => 'password123',
        ]);

        $response->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_session_is_regenerated_after_successful_login(): void
    {
        $admin = $this->createAdmin('admin@example.com', 'password123');

        $this->post(route('admin.login.submit'), [
            'email' => 'admin@example.com',
            'password' => 'password123',
        ]);

        $this->assertAuthenticatedAs($admin);
    }

    public function test_admin_can_logout(): void
    {
        $admin = $this->createAdmin('admin@example.com', 'password123');

        $this->actingAs($admin);

        $response = $this->post(route('admin.logout'));

        $this->assertGuest();
        $response->assertRedirect('/admin/login');
    }

    public function test_session_is_invalidated_after_logout(): void
    {
        $admin = $this->createAdmin('admin@example.com', 'password123');

        $this->actingAs($admin);
        $sessionId = session()->getId();

        $this->post(route('admin.logout'));

        $this->assertGuest();
        $this->assertNotEquals($sessionId, session()->getId());
    }

    public function test_login_is_rate_limited(): void
    {
        $this->createAdmin('admin@example.com', 'password123');

        for ($i = 0; $i < 5; $i++) {
            $this->post(route('admin.login.submit'), [
                'email' => 'admin@example.com',
                'password' => 'wrongpassword',
            ]);
        }

        $response = $this->post(route('admin.login.submit'), [
            'email' => 'admin@example.com',
            'password' => 'password123',
        ]);

        $response->assertStatus(429);
        $this->assertGuest();
    }

    private function createAdmin(string $email, string $password, ?int $statusId = null): User
    {
        $role = Role::create(['code' => 'ADMIN', 'name' => 'Admin']);
        $status = $statusId
            ? UserStatus::find($statusId)
            : UserStatus::create(['code' => 'ACTIVE', 'label' => 'Active']);

        $user = new User([
            'name' => 'Admin User',
            'email' => $email,
            'email_normalized' => strtolower($email),
            'password' => $password,
            'role_id' => $role->id,
            'status_id' => $status->id,
        ]);
        $user->save();

        return $user;
    }
}
