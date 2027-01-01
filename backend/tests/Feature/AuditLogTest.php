<?php

namespace Tests\Feature;

use App\Actions\Invitations\CreateInvitation;
use App\Actions\Registrations\RegisterInvitee;
use App\Jobs\SendInvitationEmail;
use App\Models\AuditLog;
use App\Models\Designer;
use App\Models\GenderOption;
use App\Models\Invitation;
use App\Models\InvitationEmailDelivery;
use App\Models\InvitationStatus;
use App\Models\Role;
use App\Models\User;
use App\Models\UserStatus;
use App\Services\AuditLogger;
use App\Services\InvitationStatusService;
use App\Services\InvitationTokenService;
use Carbon\CarbonImmutable;
use Database\Seeders\EmailDeliveryStatusSeeder;
use Database\Seeders\GenderOptionSeeder;
use Database\Seeders\InvitationStatusSeeder;
use Database\Seeders\NotificationStatusSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserStatusSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use LogicException;
use RuntimeException;
use Tests\TestCase;

class AuditLogTest extends TestCase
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
            'huntbazaar.event.date' => '2026-12-12',
            'mail.default' => 'array',
        ]);

        $this->seed([
            InvitationStatusSeeder::class,
            EmailDeliveryStatusSeeder::class,
            GenderOptionSeeder::class,
            NotificationStatusSeeder::class,
            RoleSeeder::class,
            UserStatusSeeder::class,
        ]);
    }

    public function test_admin_login_outcomes_are_audited_without_credentials(): void
    {
        $admin = $this->createAdmin('admin@example.com', 'ACTIVE');

        $this->post(route('admin.login.submit'), [
            'email' => 'admin@example.com',
            'password' => 'wrongpassword',
        ]);

        $this->post(route('admin.login.submit'), [
            'email' => 'nobody@example.com',
            'password' => 'wrongpassword',
        ]);

        $this->post(route('admin.login.submit'), [
            'email' => 'admin@example.com',
            'password' => 'password123',
        ]);

        $this->post(route('admin.logout'));

        $disabled = $this->createAdmin('disabled@example.com', 'DISABLED');
        $this->post(route('admin.login.submit'), [
            'email' => 'disabled@example.com',
            'password' => 'password123',
        ]);

        $this->assertSame(4, AuditLog::where('action', 'admin.login')->count());

        $invalid = AuditLog::where('action', 'admin.login')->where('reason', 'INVALID_CREDENTIALS')->get();
        $this->assertCount(2, $invalid);
        $this->assertNull($invalid[0]->actor_user_id);
        $this->assertSame('user', $invalid[0]->resource_type);
        $this->assertSame('unknown', $invalid[0]->resource_id);

        $success = AuditLog::where('action', 'admin.login')->where('outcome', 'SUCCESS')->sole();
        $this->assertSame($admin->id, $success->actor_user_id);
        $this->assertSame((string) $admin->id, $success->resource_id);
        $this->assertNotNull($success->correlation_id);

        $this->assertSame(1, AuditLog::where('action', 'admin.login')->where('outcome', 'FAILURE')->where('reason', 'ACCOUNT_NOT_ACTIVE')->where('actor_user_id', $disabled->id)->count());
        $this->assertSame(1, AuditLog::where('action', 'admin.logout')->where('outcome', 'SUCCESS')->where('actor_user_id', $admin->id)->count());

        $this->assertNoSecretsStored(['wrongpassword', 'password123', 'admin@example.com', 'nobody@example.com', 'disabled@example.com']);
    }

    public function test_invitation_create_and_duplicate_are_audited_with_request_correlation(): void
    {
        $admin = $this->createAdmin();

        $created = $this->actingAs($admin)->post(route('admin.invitations.store'), ['email' => 'invitee@example.com']);
        $created->assertRedirect();
        $createdId = $created->headers->get('X-Request-ID');
        $this->assertIsString($createdId);

        $duplicate = $this->actingAs($admin)->post(route('admin.invitations.store'), ['email' => 'INVITEE@example.com']);
        $duplicate->assertRedirect();
        $duplicateId = $duplicate->headers->get('X-Request-ID');

        $invitation = Invitation::sole();

        $success = AuditLog::where('action', 'invitation.create')->where('outcome', 'SUCCESS')->sole();
        $this->assertSame($admin->id, $success->actor_user_id);
        $this->assertSame('invitation', $success->resource_type);
        $this->assertSame((string) $invitation->id, $success->resource_id);
        $this->assertSame($createdId, $success->correlation_id);
        $this->assertSame([
            'delivery_id' => InvitationEmailDelivery::sole()->id,
        ], $success->metadata_redacted);

        $failure = AuditLog::where('action', 'invitation.create')->where('outcome', 'FAILURE')->sole();
        $this->assertSame($admin->id, $failure->actor_user_id);
        $this->assertSame('DUPLICATE_INVITATION', $failure->reason);
        $this->assertSame($duplicateId, $failure->correlation_id);

        $this->assertNoSecretsStored(['invitee@example.com']);
    }

    public function test_invitation_delivery_outcomes_are_audited_without_raw_token(): void
    {
        $admin = $this->createAdmin();
        $issued = app(CreateInvitation::class)->handle('Invitee@Example.com', $admin);
        $delivery = InvitationEmailDelivery::sole();

        (new SendInvitationEmail($delivery->getKey(), $issued->rawToken))
            ->handle(app(InvitationStatusService::class), app(AuditLogger::class));

        $sent = AuditLog::where('action', 'invitation.delivery')->where('outcome', 'SUCCESS')->sole();
        $this->assertNull($sent->actor_user_id);
        $this->assertSame('invitation', $sent->resource_type);
        $this->assertSame((string) $delivery->invitation_id, $sent->resource_id);
        $this->assertSame(['delivery_id' => $delivery->id], $sent->metadata_redacted);
        $this->assertNotEmpty($sent->correlation_id);

        $second = app(CreateInvitation::class)->handle('second@example.com', $admin);
        $secondDelivery = InvitationEmailDelivery::query()->where('invitation_id', '!=', $delivery->invitation_id)->sole();

        (new SendInvitationEmail($secondDelivery->getKey(), $second->rawToken))
            ->failed(new RuntimeException('delivery failed with '.$second->rawToken));

        $failed = AuditLog::where('action', 'invitation.delivery')->where('outcome', 'FAILURE')->sole();
        $this->assertSame('DELIVERY_FAILED', $failed->reason);
        $this->assertSame((string) $secondDelivery->invitation_id, $failed->resource_id);
        $this->assertNoSecretsStored([$issued->rawToken, $second->rawToken, 'Invitee@Example.com', 'second@example.com']);
    }

    public function test_registration_creation_is_audited_without_pii(): void
    {
        $admin = $this->createAdmin();
        $status = InvitationStatus::where('code', 'SENT')->firstOrFail();
        $invitation = Invitation::create([
            'email' => 'invitee@example.com',
            'email_normalized' => 'invitee@example.com',
            'status_id' => $status->id,
            'invited_by_user_id' => $admin->id,
        ]);
        $issued = app(InvitationTokenService::class)->issue(
            $invitation,
            CarbonImmutable::parse(now()->addDays(2)->toIso8601String()),
        );

        $gender = GenderOption::where('code', 'MALE')->firstOrFail();
        $designer = Designer::create([
            'name' => 'Active Designer',
            'normalized_name' => 'active-designer',
            'slug' => 'active-designer',
            'source_url' => 'https://www.huntstreet.com/designer',
            'source_synced_at' => '2026-12-20T22:36:15+07:00',
            'is_active' => true,
        ]);

        $registration = app(RegisterInvitee::class)->handle($invitation, [
            'full_name' => 'Trần Anh Đức',
            'birth_date' => '1995-05-21',
            'gender_option_id' => $gender->id,
            'designers' => [$designer->id],
        ]);

        $log = AuditLog::where('action', 'registration.create')->sole();
        $this->assertNull($log->actor_user_id);
        $this->assertSame('registration', $log->resource_type);
        $this->assertSame((string) $registration->id, $log->resource_id);
        $this->assertSame('SUCCESS', $log->outcome);
        $this->assertSame(['invitation_id' => $invitation->id], $log->metadata_redacted);

        $this->assertNoSecretsStored(['Trần Anh Đức', '1995-05-21', 'invitee@example.com', $issued->rawToken, $registration->registration_code]);
    }

    public function test_audit_logger_redacts_sensitive_metadata(): void
    {
        $admin = $this->createAdmin();

        $log = app(AuditLogger::class)->record(
            $admin,
            'test.action',
            'invitation',
            1,
            'SUCCESS',
            metadata: [
                'password' => 'hunter2',
                'raw_token' => 'tok_123',
                'token_hash' => 'abc',
                'recipient_email' => 'invitee@example.com',
                'full_name' => 'Jane Doe',
                'birth_date' => '1990-01-01',
                'nested' => ['mail_credential' => 'secret', 'safe_id' => 5],
                'note' => 'short',
                'object' => new \stdClass,
            ],
        );

        $this->assertSame([
            'password' => '[REDACTED]',
            'raw_token' => '[REDACTED]',
            'token_hash' => '[REDACTED]',
            'recipient_email' => '[REDACTED]',
            'full_name' => '[REDACTED]',
            'birth_date' => '[REDACTED]',
            'nested' => ['mail_credential' => '[REDACTED]', 'safe_id' => 5],
            'note' => 'short',
            'object' => '[REDACTED]',
        ], $log->fresh()->metadata_redacted);
    }

    public function test_audit_logs_are_append_only(): void
    {
        $admin = $this->createAdmin();
        $log = app(AuditLogger::class)->record($admin, 'invitation.create', 'invitation', 1, 'SUCCESS');

        try {
            $log->update(['outcome' => 'FAILURE']);
            $this->fail('Expected audit log updates to be rejected.');
        } catch (LogicException $e) {
            $this->assertSame('Audit logs are append-only and cannot be modified.', $e->getMessage());
        }

        try {
            $log->delete();
            $this->fail('Expected audit log deletes to be rejected.');
        } catch (LogicException $e) {
            $this->assertSame('Audit logs are append-only and cannot be deleted.', $e->getMessage());
        }

        $this->assertSame('SUCCESS', $log->fresh()->outcome);
    }

    public function test_admin_invitation_detail_shows_audit_events(): void
    {
        $admin = $this->createAdmin();

        $issued = app(CreateInvitation::class)->handle('invitee@example.com', $admin);
        $invitation = Invitation::sole();

        $response = $this->actingAs($admin)->get(route('admin.invitations.show', $invitation));

        $response->assertOk()
            ->assertSee('Audit events')
            ->assertSee('invitation.create')
            ->assertSee('SUCCESS')
            ->assertSee($admin->name)
            ->assertDontSee($issued->rawToken);
    }

    /**
     * @param  list<string>  $secrets
     */
    private function assertNoSecretsStored(array $secrets): void
    {
        $stored = json_encode(AuditLog::all()->map->getAttributes()->all(), JSON_THROW_ON_ERROR);

        foreach ($secrets as $secret) {
            $this->assertStringNotContainsString($secret, $stored);
        }
    }

    private function createAdmin(string $email = 'admin@example.com', string $statusCode = 'ACTIVE'): User
    {
        $role = Role::where('code', 'ADMIN')->firstOrFail();
        $status = UserStatus::where('code', $statusCode)->firstOrFail();

        $user = new User([
            'name' => 'Admin User',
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
