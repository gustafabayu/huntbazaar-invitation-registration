<?php

namespace Tests\Feature;

use App\Models\Invitation;
use App\Models\InvitationEmailDelivery;
use App\Models\InvitationStatus;
use App\Models\InvitationToken;
use App\Models\Role;
use App\Models\User;
use App\Models\UserStatus;
use App\Support\InvitationLink;
use Carbon\CarbonImmutable;
use Database\Seeders\EmailDeliveryStatusSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CreateInvitationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();

        config([
            'huntbazaar.deadline.override_at' => null,
            'huntbazaar.deadline.technical_test_received_at' => '2026-11-15T10:31:27+07:00',
            'huntbazaar.deadline.timezone' => 'Asia/Jakarta',
            'huntbazaar.invitation.path' => 'invitation',
        ]);

        InvitationStatus::create([
            'code' => 'PENDING_SEND',
            'label' => 'Pending',
            'display_order' => 1,
        ]);

        $this->seed(EmailDeliveryStatusSeeder::class);
    }

    public function test_admin_can_create_invitation(): void
    {
        $admin = $this->createUser('ADMIN', 'ACTIVE', 'admin@example.com');

        $response = $this->actingAs($admin)
            ->from('/admin/dashboard')
            ->post(route('admin.invitations.store'), ['email' => 'Invitee@Example.com']);

        $response->assertRedirect('/admin/dashboard');
        $response->assertSessionHasNoErrors();
        $response->assertSessionHas('status');

        $invitation = Invitation::sole();
        $this->assertSame('Invitee@Example.com', $invitation->email);
        $this->assertSame('invitee@example.com', $invitation->email_normalized);
        $this->assertSame($admin->id, $invitation->invited_by_user_id);
        $this->assertSame('PENDING_SEND', $invitation->status->code);

        $token = InvitationToken::sole();
        $this->assertSame($invitation->id, $token->invitation_id);
        $this->assertSame(1, $token->version);
        $this->assertSame(
            CarbonImmutable::parse('2026-12-15T10:31:27+07:00')->timestamp,
            $token->expires_at->timestamp,
        );

        $delivery = InvitationEmailDelivery::sole();
        $this->assertSame($invitation->id, $delivery->invitation_id);
        $this->assertSame('QUEUED', $delivery->status->code);
        $this->assertSame('Invitee@Example.com', $delivery->recipient_email_snapshot);
        $this->assertSame('INVITATION', $delivery->message_type);
        $this->assertSame(
            sprintf('huntbazaar:invitation:%d:token:%d', $invitation->id, $token->id),
            $delivery->deduplication_key,
        );
        $this->assertSame(0, $delivery->attempt_count);
        $this->assertNotNull($delivery->scheduled_at);
    }

    public function test_duplicate_invitation_returns_error_and_creates_one(): void
    {
        $admin = $this->createUser('ADMIN', 'ACTIVE', 'admin@example.com');

        $this->actingAs($admin)
            ->post(route('admin.invitations.store'), ['email' => 'invitee@example.com']);

        $response = $this->actingAs($admin)
            ->from('/admin/dashboard')
            ->post(route('admin.invitations.store'), ['email' => 'Invitee@Example.com']);

        $response->assertRedirect('/admin/dashboard');
        $response->assertSessionHasErrors('email');
        $this->assertSame(1, Invitation::count());
        $this->assertSame(1, InvitationToken::count());
        $this->assertSame(1, InvitationEmailDelivery::count());
    }

    public function test_invalid_email_is_rejected(): void
    {
        $admin = $this->createUser('ADMIN', 'ACTIVE', 'admin@example.com');

        $response = $this->actingAs($admin)
            ->post(route('admin.invitations.store'), ['email' => 'not-an-email']);

        $response->assertSessionHasErrors('email');
        $this->assertSame(0, Invitation::count());
    }

    public function test_missing_email_is_rejected(): void
    {
        $admin = $this->createUser('ADMIN', 'ACTIVE', 'admin@example.com');

        $response = $this->actingAs($admin)
            ->post(route('admin.invitations.store'), []);

        $response->assertSessionHasErrors('email');
        $this->assertSame(0, Invitation::count());
    }

    public function test_guest_cannot_create_invitation(): void
    {
        $response = $this->post(route('admin.invitations.store'), ['email' => 'invitee@example.com']);

        $response->assertRedirect(route('admin.login'));
        $this->assertSame(0, Invitation::count());
    }

    public function test_invitee_cannot_create_invitation(): void
    {
        $invitee = $this->createUser('INVITEE', 'ACTIVE', 'invitee@example.com');

        $response = $this->actingAs($invitee)
            ->post(route('admin.invitations.store'), ['email' => 'target@example.com']);

        $response->assertStatus(403);
        $this->assertSame(0, Invitation::count());
    }

    public function test_invitation_link_uses_configured_path(): void
    {
        $this->assertSame(
            url('/invitation/raw-token-value'),
            InvitationLink::for('raw-token-value'),
        );
    }

    public function test_dashboard_shows_create_invitation_form(): void
    {
        $admin = $this->createUser('ADMIN', 'ACTIVE', 'admin@example.com');

        $response = $this->actingAs($admin)->get(route('admin.dashboard'));

        $response->assertStatus(200);
        $response->assertSee('Create Invitation');
        $response->assertSee(route('admin.invitations.store'), false);
    }

    private function createUser(string $roleCode, string $statusCode, string $email): User
    {
        $role = Role::firstOrCreate(['code' => $roleCode], ['name' => $roleCode]);
        $status = UserStatus::firstOrCreate(['code' => $statusCode], ['label' => $statusCode]);

        $user = new User([
            'name' => 'Test User',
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
