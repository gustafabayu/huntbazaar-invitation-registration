<?php

namespace Tests\Feature;

use App\Models\EmailDeliveryStatus;
use App\Models\Invitation;
use App\Models\InvitationEmailDelivery;
use App\Models\InvitationStatus;
use App\Models\Role;
use App\Models\User;
use App\Models\UserStatus;
use App\Services\InvitationStatusService;
use Database\Seeders\EmailDeliveryStatusSeeder;
use Database\Seeders\InvitationStatusSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserStatusSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminDashboardMetricsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            InvitationStatusSeeder::class,
            EmailDeliveryStatusSeeder::class,
            RoleSeeder::class,
            UserStatusSeeder::class,
        ]);

        $this->admin = User::create([
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'email_normalized' => 'admin@example.com',
            'password' => 'password123',
            'role_id' => Role::where('code', 'ADMIN')->value('id'),
            'status_id' => UserStatus::where('code', 'ACTIVE')->value('id'),
        ]);
    }

    public function test_dashboard_shows_zero_metrics_when_no_invitations_exist(): void
    {
        $response = $this->actingAs($this->admin)->get(route('admin.dashboard'));

        $response->assertOk()
            ->assertSeeInOrder([
                'Total invitations', '0',
                'Pending send', '0',
                'Sent', '0',
                'Opened', '0',
                'Registered', '0',
                'Expired', '0',
                'Revoked', '0',
                'Delivery failures', '0',
            ]);
    }

    public function test_dashboard_aggregates_invitation_statuses_and_delivery_failures_from_database(): void
    {
        $pendingSend = $this->makeInvitation('PENDING_SEND');
        $this->makeInvitation('PENDING_SEND');
        $sent = $this->makeInvitation('SENT');
        $this->makeInvitation('OPENED');
        $this->makeInvitation('OPENED');
        $this->makeInvitation('OPENED');
        $this->makeInvitation('REGISTERED');
        $this->makeInvitation('REGISTERED');
        $this->makeInvitation('EXPIRED');
        $this->makeInvitation('REVOKED');

        foreach (['QUEUED', 'SENDING', 'SENT', 'RETRYING'] as $statusCode) {
            $this->makeDelivery($sent, $statusCode);
        }

        $this->makeDelivery($pendingSend, 'FAILED');
        $this->makeDelivery($pendingSend, 'FAILED');

        $response = $this->actingAs($this->admin)->get(route('admin.dashboard'));

        $response->assertOk()
            ->assertSeeInOrder([
                'Total invitations', '10',
                'Pending send', '2',
                'Sent', '1',
                'Opened', '3',
                'Registered', '2',
                'Expired', '1',
                'Revoked', '1',
                'Delivery failures', '2',
            ]);
    }

    public function test_dashboard_metrics_reflect_invitation_status_transitions(): void
    {
        $invitation = $this->makeInvitation('SENT');
        $statuses = app(InvitationStatusService::class);

        $this->actingAs($this->admin)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSeeInOrder(['Total invitations', '1', 'Pending send', '0', 'Sent', '1', 'Opened', '0']);

        $statuses->markOpened($invitation);

        $this->actingAs($this->admin)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSeeInOrder(['Total invitations', '1', 'Pending send', '0', 'Sent', '0', 'Opened', '1']);
    }

    private function makeInvitation(string $statusCode): Invitation
    {
        $email = uniqid('invitee', true).'@example.com';

        return Invitation::create([
            'email' => $email,
            'email_normalized' => strtolower($email),
            'status_id' => InvitationStatus::where('code', $statusCode)->value('id'),
            'invited_by_user_id' => $this->admin->id,
        ]);
    }

    private function makeDelivery(Invitation $invitation, string $statusCode): InvitationEmailDelivery
    {
        return InvitationEmailDelivery::create([
            'invitation_id' => $invitation->id,
            'status_id' => EmailDeliveryStatus::where('code', $statusCode)->value('id'),
            'recipient_email_snapshot' => $invitation->email,
            'message_type' => 'INVITATION',
            'deduplication_key' => uniqid('delivery', true),
        ]);
    }
}
