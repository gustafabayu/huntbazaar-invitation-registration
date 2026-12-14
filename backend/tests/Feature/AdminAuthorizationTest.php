<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Models\UserStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_is_redirected_from_admin_dashboard(): void
    {
        $response = $this->get(route('admin.dashboard'));

        $response->assertRedirect(route('admin.login'));
    }

    public function test_guest_json_request_gets_401(): void
    {
        $response = $this->getJson(route('admin.dashboard'));

        $response->assertStatus(401);
    }

    public function test_invitee_role_is_forbidden(): void
    {
        $user = $this->createUser('INVITEE', 'ACTIVE');

        $response = $this->actingAs($user)->get(route('admin.dashboard'));

        $response->assertStatus(403);
    }

    public function test_invitee_json_request_gets_403(): void
    {
        $user = $this->createUser('INVITEE', 'ACTIVE');

        $response = $this->actingAs($user)->getJson(route('admin.dashboard'));

        $response->assertStatus(403);
    }

    public function test_admin_can_access_dashboard(): void
    {
        $user = $this->createUser('ADMIN', 'ACTIVE');

        $response = $this->actingAs($user)->get(route('admin.dashboard'));

        $response->assertStatus(200);
        $response->assertSee($user->email);
    }

    public function test_super_admin_can_access_dashboard(): void
    {
        $user = $this->createUser('SUPER_ADMIN', 'ACTIVE');

        $response = $this->actingAs($user)->get(route('admin.dashboard'));

        $response->assertStatus(200);
    }

    public function test_disabled_admin_active_session_is_terminated(): void
    {
        $user = $this->createUser('ADMIN', 'DISABLED');

        $response = $this->actingAs($user)->get(route('admin.dashboard'));

        $response->assertRedirect(route('admin.login'));
        $this->assertGuest();
    }

    public function test_session_cookie_is_http_only_and_same_site(): void
    {
        $this->assertTrue(config('session.http_only'));
        $this->assertContains(config('session.same_site'), ['lax', 'strict']);
    }

    public function test_session_cookie_secure_defaults_to_false_in_testing(): void
    {
        $this->assertFalse(config('session.secure'));
    }

    private function createUser(string $roleCode, string $statusCode): User
    {
        $role = Role::firstOrCreate(['code' => $roleCode], ['name' => $roleCode]);
        $status = UserStatus::firstOrCreate(['code' => $statusCode], ['label' => $statusCode]);

        $user = new User([
            'name' => 'Test '.$roleCode,
            'email' => strtolower($roleCode).'@example.com',
            'email_normalized' => strtolower($roleCode).'@example.com',
            'password' => 'password123',
            'role_id' => $role->id,
            'status_id' => $status->id,
        ]);
        $user->save();

        return $user;
    }
}
