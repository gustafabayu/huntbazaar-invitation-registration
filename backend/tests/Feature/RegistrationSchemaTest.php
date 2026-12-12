<?php

namespace Tests\Feature;

use Database\Seeders\NotificationStatusSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class RegistrationSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_tables_have_expected_columns(): void
    {
        $this->assertTrue(Schema::hasColumns('notification_statuses', [
            'id', 'code', 'label', 'description', 'created_at', 'updated_at',
        ]));
        $this->assertTrue(Schema::hasColumns('registrations', [
            'id', 'invitation_id', 'registration_code', 'full_name', 'birth_date',
            'gender_option_id', 'registered_at', 'created_at', 'updated_at',
        ]));
        $this->assertTrue(Schema::hasColumns('registration_designer', [
            'id', 'registration_id', 'designer_id', 'created_at',
        ]));
        $this->assertTrue(Schema::hasColumns('notifications', [
            'id', 'registration_id', 'status_id', 'channel', 'template_key',
            'recipient_email_snapshot', 'deduplication_key', 'scheduled_at', 'sent_at',
            'attempt_count', 'provider_message_id', 'last_error_code', 'created_at', 'updated_at',
        ]));
        $this->assertTrue(Schema::hasColumns('audit_logs', [
            'id', 'actor_user_id', 'action', 'resource_type', 'resource_id',
            'outcome', 'reason', 'correlation_id', 'metadata_redacted', 'created_at',
        ]));
    }

    public function test_invitation_id_is_unique(): void
    {
        $registrationId = $this->createRegistration();

        $this->assertQueryFails(fn () => $this->createRegistration());
    }

    public function test_registration_code_is_unique(): void
    {
        $fixtures = $this->createFixtures();
        $invitationId2 = $this->createInvitation($fixtures, 'second@example.com');

        $this->createRegistration(invitationId: $invitationId2, code: 'CODE-001', fixtures: $fixtures);

        $invitationId3 = $this->createInvitation($fixtures, 'third@example.com');
        $this->assertQueryFails(fn () => $this->createRegistration(invitationId: $invitationId3, code: 'CODE-001', fixtures: $fixtures));
    }

    public function test_registration_designer_pair_is_unique(): void
    {
        $registrationId = $this->createRegistration();
        $designerId = $this->createDesigner();

        DB::table('registration_designer')->insert([
            'registration_id' => $registrationId,
            'designer_id' => $designerId,
        ]);

        $this->assertQueryFails(fn () => DB::table('registration_designer')->insert([
            'registration_id' => $registrationId,
            'designer_id' => $designerId,
        ]));
    }

    public function test_notification_deduplication_key_is_unique(): void
    {
        $registrationId = $this->createRegistration();
        $statusId = $this->createNotificationStatus();

        $this->createNotification($registrationId, $statusId, 'reg:1');

        $this->assertQueryFails(fn () => $this->createNotification($registrationId, $statusId, 'reg:1'));
    }

    public function test_seeder_creates_the_prd_notification_statuses(): void
    {
        $this->seed(NotificationStatusSeeder::class);

        $codes = DB::table('notification_statuses')->orderBy('id')->pluck('code')->all();

        $this->assertSame(['SCHEDULED', 'PROCESSING', 'SENT', 'RETRYING', 'FAILED'], $codes);
    }

    public function test_notification_status_seeder_is_idempotent(): void
    {
        $this->seed(NotificationStatusSeeder::class);
        $this->seed(NotificationStatusSeeder::class);

        $this->assertSame(5, DB::table('notification_statuses')->count());
    }

    public function test_registration_requires_invitation_and_gender(): void
    {
        $fixtures = $this->createFixtures();

        $this->assertQueryFails(fn () => DB::table('registrations')->insert([
            'registration_code' => 'CODE',
            'full_name' => 'Name',
            'birth_date' => '1990-01-01',
            'gender_option_id' => $fixtures['genderId'],
            'registered_at' => now(),
        ]));

        $this->assertQueryFails(fn () => DB::table('registrations')->insert([
            'invitation_id' => $fixtures['invitationId'],
            'registration_code' => 'CODE',
            'full_name' => 'Name',
            'birth_date' => '1990-01-01',
            'registered_at' => now(),
        ]));
    }

    public function test_pivot_requires_valid_registration_and_designer(): void
    {
        $registrationId = $this->createRegistration();
        $designerId = $this->createDesigner();

        $this->assertQueryFails(fn () => DB::table('registration_designer')->insert([
            'registration_id' => 999999,
            'designer_id' => $designerId,
        ]));

        $this->assertQueryFails(fn () => DB::table('registration_designer')->insert([
            'registration_id' => $registrationId,
            'designer_id' => 999999,
        ]));
    }

    public function test_referenced_records_cannot_be_deleted(): void
    {
        $fixtures = $this->createFixtures();
        $registrationId = $this->createRegistration(fixtures: $fixtures);
        $designerId = $this->createDesigner();

        DB::table('registration_designer')->insert([
            'registration_id' => $registrationId,
            'designer_id' => $designerId,
        ]);

        $statusId = $this->createNotificationStatus();
        $this->createNotification($registrationId, $statusId, 'reg:1');

        DB::table('audit_logs')->insert([
            'actor_user_id' => $fixtures['adminId'],
            'action' => 'create_registration',
            'resource_type' => 'registration',
            'resource_id' => (string) $registrationId,
            'outcome' => 'success',
            'correlation_id' => 'test-123',
        ]);

        $this->assertQueryFails(fn () => DB::table('invitations')->where('id', $fixtures['invitationId'])->delete());
        $this->assertQueryFails(fn () => DB::table('gender_options')->where('id', $fixtures['genderId'])->delete());
        $this->assertQueryFails(fn () => DB::table('registrations')->where('id', $registrationId)->delete());
        $this->assertQueryFails(fn () => DB::table('designers')->where('id', $designerId)->delete());
        $this->assertQueryFails(fn () => DB::table('notification_statuses')->where('id', $statusId)->delete());
        $this->assertQueryFails(fn () => DB::table('users')->where('id', $fixtures['adminId'])->delete());
    }

    private function createRegistration(?int $invitationId = null, string $code = 'CODE-123', ?array $fixtures = null): int
    {
        $fixtures = $fixtures ?? $this->createFixtures();

        return DB::table('registrations')->insertGetId([
            'invitation_id' => $invitationId ?? $fixtures['invitationId'],
            'registration_code' => $code,
            'full_name' => 'Full Name',
            'birth_date' => '1990-01-01',
            'gender_option_id' => $fixtures['genderId'],
            'registered_at' => now(),
        ]);
    }

    private function createFixtures(): array
    {
        $roleId = DB::table('roles')->insertGetId(['code' => 'ADMIN', 'name' => 'Admin']);
        $userStatusId = DB::table('user_statuses')->insertGetId(['code' => 'ACTIVE', 'label' => 'Active']);
        $adminId = DB::table('users')->insertGetId([
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'email_normalized' => 'admin@example.com',
            'password' => 'hash',
            'role_id' => $roleId,
            'status_id' => $userStatusId,
        ]);

        $invitationStatusId = DB::table('invitation_statuses')->insertGetId([
            'code' => 'REGISTERED',
            'label' => 'Registered',
            'is_terminal' => true,
            'display_order' => 1,
        ]);

        $invitationId = $this->createInvitation(compact('invitationStatusId', 'adminId'));
        $genderId = DB::table('gender_options')->insertGetId(['code' => 'MALE', 'label' => 'Male', 'display_order' => 1]);

        return compact('adminId', 'invitationStatusId', 'invitationId', 'genderId');
    }

    private function createInvitation(array $fixtures, string $email = 'invitee@example.com'): int
    {
        return DB::table('invitations')->insertGetId([
            'email' => $email,
            'email_normalized' => $email,
            'status_id' => $fixtures['invitationStatusId'],
            'invited_by_user_id' => $fixtures['adminId'],
        ]);
    }

    private function createDesigner(): int
    {
        return DB::table('designers')->insertGetId([
            'name' => 'Designer',
            'normalized_name' => 'designer',
            'source_url' => 'https://example.com',
            'source_synced_at' => now(),
        ]);
    }

    private function createNotificationStatus(): int
    {
        return DB::table('notification_statuses')->insertGetId([
            'code' => 'SCHEDULED',
            'label' => 'Scheduled',
        ]);
    }

    private function createNotification(int $registrationId, int $statusId, string $dedupKey): int
    {
        return DB::table('notifications')->insertGetId([
            'registration_id' => $registrationId,
            'status_id' => $statusId,
            'recipient_email_snapshot' => 'invitee@example.com',
            'deduplication_key' => $dedupKey,
            'scheduled_at' => now(),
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
