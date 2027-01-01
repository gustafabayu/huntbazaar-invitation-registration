<?php

namespace Tests\Feature;

use App\Actions\Invitations\CreateInvitation;
use App\Models\EmailDeliveryStatus;
use App\Models\Invitation;
use App\Models\InvitationEmailDelivery;
use App\Models\Role;
use App\Models\User;
use App\Models\UserStatus;
use App\Services\InvitationStatusService;
use Carbon\CarbonImmutable;
use Database\Seeders\EmailDeliveryStatusSeeder;
use Database\Seeders\InvitationStatusSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserStatusSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AdminInvitationDeliveryHistoryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();

        config([
            'huntbazaar.deadline.override_at' => now()->addMonth()->toIso8601String(),
            'huntbazaar.deadline.technical_test_received_at' => '2026-11-15T10:31:27+07:00',
            'huntbazaar.deadline.timezone' => 'Asia/Jakarta',
            'huntbazaar.invitation.path' => 'invitation',
            'huntbazaar.event.name' => 'HUNTBAZAAR',
            'huntbazaar.event.timezone' => 'Asia/Jakarta',
        ]);

        $this->seed([
            InvitationStatusSeeder::class,
            EmailDeliveryStatusSeeder::class,
            RoleSeeder::class,
            UserStatusSeeder::class,
        ]);
    }

    public function test_admin_can_view_delivery_history_without_raw_token(): void
    {
        $admin = $this->createUser('ADMIN', 'ACTIVE', 'admin@example.com');
        $issued = app(CreateInvitation::class)->handle('Invitee@Example.com', $admin);
        $invitation = Invitation::sole();
        $delivery = InvitationEmailDelivery::sole();

        $scheduledAt = CarbonImmutable::parse('2026-12-16 08:00:00', config('app.timezone'));
        $lastAttemptAt = CarbonImmutable::parse('2026-12-16 08:05:00', config('app.timezone'));
        $sentAt = CarbonImmutable::parse('2026-12-16 08:06:00', config('app.timezone'));

        $delivery->status_id = $this->deliveryStatusId('SENT');
        $delivery->attempt_count = 2;
        $delivery->provider_message_id = 'provider-msg-123';
        $delivery->scheduled_at = $scheduledAt;
        $delivery->last_attempt_at = $lastAttemptAt;
        $delivery->sent_at = $sentAt;
        $delivery->last_error_code = null;
        $delivery->save();

        app(InvitationStatusService::class)->markSent($invitation);

        $response = $this->actingAs($admin)->get(route('admin.invitations.show', $invitation));

        $response->assertOk()
            ->assertSee('Invitation Detail')
            ->assertSee('Invitee@Example.com')
            ->assertSee('Invited by')
            ->assertSee('Admin User')
            ->assertSee('Terkirim')
            ->assertSee('Delivery history')
            ->assertSee('Asia/Jakarta')
            ->assertSee('Sent')
            ->assertSee('provider-msg-123')
            ->assertSee($scheduledAt->copy()->timezone('Asia/Jakarta')->format('Y-m-d H:i:s'))
            ->assertSee($lastAttemptAt->copy()->timezone('Asia/Jakarta')->format('Y-m-d H:i:s'))
            ->assertSee($sentAt->copy()->timezone('Asia/Jakarta')->format('Y-m-d H:i:s'))
            ->assertSee('None')
            ->assertDontSee($issued->rawToken)
            ->assertDontSee($issued->token->token_hash)
            ->assertDontSee('token_hash');
    }

    public function test_failed_delivery_shows_safe_error_code_and_rejection_attempt_time(): void
    {
        $admin = $this->createUser('ADMIN', 'ACTIVE', 'admin@example.com');
        app(CreateInvitation::class)->handle('Invitee@Example.com', $admin);
        $invitation = Invitation::sole();
        $delivery = InvitationEmailDelivery::sole();

        $lastAttemptAt = CarbonImmutable::parse('2026-12-16 09:15:00', config('app.timezone'));

        $delivery->status_id = $this->deliveryStatusId('FAILED');
        $delivery->attempt_count = 4;
        $delivery->last_attempt_at = $lastAttemptAt;
        $delivery->last_error_code = 'MAIL_TRANSPORT_ERROR';
        $delivery->save();

        $response = $this->actingAs($admin)->get(route('admin.invitations.show', $invitation));

        $response->assertOk()
            ->assertSee('Failed')
            ->assertSee('MAIL_TRANSPORT_ERROR')
            ->assertSee($lastAttemptAt->copy()->timezone('Asia/Jakarta')->format('Y-m-d H:i:s'))
            ->assertSee('Not available')
            ->assertDontSee('token_hash');
    }

    public function test_invitation_detail_shows_empty_delivery_state(): void
    {
        $admin = $this->createUser('ADMIN', 'ACTIVE', 'admin@example.com');
        app(CreateInvitation::class)->handle('Invitee@Example.com', $admin);
        $invitation = Invitation::sole();

        InvitationEmailDelivery::query()->delete();

        $response = $this->actingAs($admin)->get(route('admin.invitations.show', $invitation));

        $response->assertOk()
            ->assertSee('No delivery records yet.')
            ->assertDontSee('Invitation email delivery history');
    }

    public function test_guest_cannot_view_invitation_detail(): void
    {
        $admin = $this->createUser('ADMIN', 'ACTIVE', 'admin@example.com');
        app(CreateInvitation::class)->handle('Invitee@Example.com', $admin);
        $invitation = Invitation::sole();

        $response = $this->get(route('admin.invitations.show', $invitation));

        $response->assertRedirect(route('admin.login'));
    }

    public function test_invitee_cannot_view_invitation_detail(): void
    {
        $admin = $this->createUser('ADMIN', 'ACTIVE', 'admin@example.com');
        $invitee = $this->createUser('INVITEE', 'ACTIVE', 'invitee@example.com');
        app(CreateInvitation::class)->handle('Invitee@Example.com', $admin);
        $invitation = Invitation::sole();

        $response = $this->actingAs($invitee)->get(route('admin.invitations.show', $invitation));

        $response->assertStatus(403);
    }

    public function test_unknown_invitation_returns_not_found_for_admin(): void
    {
        $admin = $this->createUser('ADMIN', 'ACTIVE', 'admin@example.com');

        $response = $this->actingAs($admin)->get(route('admin.invitations.show', 999999));

        $response->assertNotFound();
    }

    public function test_adversarial_values_are_output_encoded_on_admin_detail(): void
    {
        $admin = $this->createUser('ADMIN', 'ACTIVE', 'admin@example.com');
        $admin->update(['name' => '<script>alert("admin")</script>']);

        app(CreateInvitation::class)->handle('Invitee@Example.com', $admin);
        $invitation = Invitation::sole();
        $invitation->forceFill(['email' => '<img src=x onerror=alert(1)>'])->save();

        $response = $this->actingAs($admin)->get(route('admin.invitations.show', $invitation));

        $response->assertOk()
            ->assertDontSee('<script>alert("admin")</script>', false)
            ->assertDontSee('<img src=x onerror=alert(1)>', false)
            ->assertSee('&lt;script&gt;alert(&quot;admin&quot;)&lt;/script&gt;', false)
            ->assertSee('&lt;img src=x onerror=alert(1)&gt;', false);
    }

    private function deliveryStatusId(string $code): int
    {
        return (int) EmailDeliveryStatus::where('code', $code)->value('id');
    }

    private function createUser(string $roleCode, string $statusCode, string $email): User
    {
        $role = Role::where('code', $roleCode)->firstOrFail();
        $status = UserStatus::where('code', $statusCode)->firstOrFail();

        $user = new User([
            'name' => $roleCode === 'ADMIN' ? 'Admin User' : 'Invitee User',
            'email' => $email,
            'email_normalized' => strtolower($email),
            'password' => 'password123',
            'role_id' => $role->id,
            'status_id' => $status->id,
        ]);
        $user->save();

        return $user;
    }
}
