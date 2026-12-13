<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Designer;
use App\Models\EmailDeliveryStatus;
use App\Models\GenderOption;
use App\Models\Invitation;
use App\Models\InvitationEmailDelivery;
use App\Models\InvitationStatus;
use App\Models\InvitationToken;
use App\Models\Notification;
use App\Models\NotificationStatus;
use App\Models\Registration;
use App\Models\Role;
use App\Models\User;
use App\Models\UserStatus;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class EloquentRelationshipsTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_role_and_status_relationships(): void
    {
        $this->seed(DatabaseSeeder::class);

        $role = Role::where('code', 'ADMIN')->firstOrFail();
        $status = UserStatus::where('code', 'ACTIVE')->firstOrFail();

        $user = User::create([
            'name' => 'Admin User',
            'email' => 'admin@example.com',
            'email_normalized' => 'admin@example.com',
            'password' => Hash::make('secret-password'),
            'role_id' => $role->id,
            'status_id' => $status->id,
        ]);

        $this->assertTrue($user->role->is($role));
        $this->assertTrue($user->status->is($status));
        $this->assertTrue($role->users->contains($user));
        $this->assertTrue($status->users->contains($user));
    }

    public function test_invitation_relationships_and_eager_loading_status(): void
    {
        $this->seed(DatabaseSeeder::class);

        $admin = $this->createAdminUser();
        $invStatus = InvitationStatus::where('code', 'PENDING_SEND')->firstOrFail();
        $deliveryStatus = EmailDeliveryStatus::where('code', 'QUEUED')->firstOrFail();

        $invitation = Invitation::create([
            'email' => 'Invitee@Example.com',
            'email_normalized' => 'invitee@example.com',
            'status_id' => $invStatus->id,
            'invited_by_user_id' => $admin->id,
        ]);

        $token = InvitationToken::create([
            'invitation_id' => $invitation->id,
            'token_hash' => hash('sha256', 'sample-token'),
            'version' => 1,
            'expires_at' => now()->addDays(7),
        ]);

        $delivery = InvitationEmailDelivery::create([
            'invitation_id' => $invitation->id,
            'status_id' => $deliveryStatus->id,
            'recipient_email_snapshot' => 'invitee@example.com',
            'message_type' => 'INVITATION',
            'deduplication_key' => 'inv:'.$invitation->id.':v1',
        ]);

        $loaded = Invitation::with(['status', 'invitedBy', 'tokens', 'emailDeliveries'])->findOrFail($invitation->id);

        $this->assertTrue($loaded->status->is($invStatus));
        $this->assertSame('PENDING_SEND', $loaded->status->code);
        $this->assertTrue($loaded->invitedBy->is($admin));
        $this->assertTrue($loaded->tokens->contains($token));
        $this->assertTrue($loaded->emailDeliveries->contains($delivery));

        $this->assertTrue($token->invitation->is($invitation));
        $this->assertArrayNotHasKey('token_hash', $token->toArray());
        $this->assertTrue($delivery->invitation->is($invitation));
        $this->assertTrue($delivery->status->is($deliveryStatus));
        $this->assertTrue($invStatus->invitations->contains($invitation));
        $this->assertTrue($deliveryStatus->deliveries->contains($delivery));
        $this->assertTrue($admin->invitations->contains($invitation));
    }

    public function test_registration_designer_gender_and_notification_relationships(): void
    {
        $this->seed(DatabaseSeeder::class);

        $admin = $this->createAdminUser();
        $invStatus = InvitationStatus::where('code', 'REGISTERED')->firstOrFail();
        $gender = GenderOption::where('code', 'FEMALE')->firstOrFail();
        $notifStatus = NotificationStatus::where('code', 'SCHEDULED')->firstOrFail();

        $invitation = Invitation::create([
            'email' => 'guest@example.com',
            'email_normalized' => 'guest@example.com',
            'status_id' => $invStatus->id,
            'invited_by_user_id' => $admin->id,
        ]);

        $designer = Designer::create([
            'name' => 'Test Designer',
            'normalized_name' => 'test designer',
            'slug' => 'test-designer',
            'source_name' => 'HuntStreet',
            'source_url' => 'https://www.huntstreet.com/designers',
            'source_synced_at' => now(),
            'is_active' => true,
        ]);

        $registration = Registration::create([
            'invitation_id' => $invitation->id,
            'registration_code' => 'HB-2026-ABCD12',
            'full_name' => 'Guest Name',
            'birth_date' => '1995-06-15',
            'gender_option_id' => $gender->id,
            'registered_at' => now(),
        ]);

        $registration->designers()->attach($designer->id);

        $notification = Notification::create([
            'registration_id' => $registration->id,
            'status_id' => $notifStatus->id,
            'channel' => 'EMAIL',
            'template_key' => 'HUNTBAZAAR_THANK_YOU',
            'recipient_email_snapshot' => 'guest@example.com',
            'deduplication_key' => 'thankyou:reg:'.$registration->id,
            'scheduled_at' => now()->addHour(),
        ]);

        $this->assertTrue($invitation->registration->is($registration));
        $this->assertTrue($registration->invitation->is($invitation));
        $this->assertTrue($registration->genderOption->is($gender));
        $this->assertTrue($gender->registrations->contains($registration));
        $this->assertTrue($registration->designers->contains($designer));
        $this->assertTrue($designer->registrations->contains($registration));
        $this->assertTrue($registration->notifications->contains($notification));
        $this->assertTrue($notification->registration->is($registration));
        $this->assertTrue($notification->status->is($notifStatus));
        $this->assertTrue($notifStatus->notifications->contains($notification));
    }

    public function test_audit_log_actor_relationship_and_casts(): void
    {
        $this->seed(DatabaseSeeder::class);

        $admin = $this->createAdminUser();

        $log = AuditLog::create([
            'actor_user_id' => $admin->id,
            'action' => 'invitation.created',
            'resource_type' => 'invitation',
            'resource_id' => '1',
            'outcome' => 'success',
            'correlation_id' => '00000000-0000-0000-0000-000000000001',
            'metadata_redacted' => ['email_domain' => 'example.com'],
        ]);

        $this->assertTrue($log->actor->is($admin));
        $this->assertTrue($admin->auditLogs->contains($log));
        $this->assertSame(['email_domain' => 'example.com'], $log->metadata_redacted);
        $this->assertNotNull($log->created_at);
    }

    private function createAdminUser(): User
    {
        $role = Role::where('code', 'ADMIN')->firstOrFail();
        $status = UserStatus::where('code', 'ACTIVE')->firstOrFail();

        return User::create([
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'email_normalized' => 'admin@example.com',
            'password' => Hash::make('secret-password'),
            'role_id' => $role->id,
            'status_id' => $status->id,
        ]);
    }
}
