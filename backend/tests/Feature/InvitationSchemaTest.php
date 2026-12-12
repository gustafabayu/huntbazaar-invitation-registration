<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class InvitationSchemaTest extends TestCase
{
    use RefreshDatabase;

    private ?int $roleId = null;

    private ?int $userStatusId = null;

    private ?int $adminId = null;

    public function test_invitation_tables_have_expected_columns(): void
    {
        $this->assertTrue(Schema::hasColumns('email_delivery_statuses', [
            'id', 'code', 'label', 'description', 'created_at', 'updated_at',
        ]));
        $this->assertTrue(Schema::hasColumns('invitations', [
            'id', 'email', 'email_normalized', 'status_id', 'invited_by_user_id',
            'first_sent_at', 'last_sent_at', 'first_accessed_at', 'registered_at',
            'expired_at', 'revoked_at', 'created_at', 'updated_at',
        ]));
        $this->assertTrue(Schema::hasColumns('invitation_tokens', [
            'id', 'invitation_id', 'token_hash', 'version', 'expires_at',
            'used_at', 'revoked_at', 'created_at',
        ]));
        $this->assertTrue(Schema::hasColumns('invitation_email_deliveries', [
            'id', 'invitation_id', 'status_id', 'recipient_email_snapshot', 'message_type',
            'deduplication_key', 'attempt_count', 'provider_message_id', 'scheduled_at',
            'sent_at', 'last_attempt_at', 'last_error_code', 'created_at', 'updated_at',
        ]));
    }

    public function test_invitation_email_is_unique_per_event(): void
    {
        $statusId = $this->createInvitationStatus();
        $this->createInvitation($statusId, 'invitee@example.com');

        $this->assertQueryFails(fn () => $this->createInvitation($statusId, 'invitee@example.com'));
    }

    public function test_invitation_requires_status(): void
    {
        $this->assertQueryFails(fn () => DB::table('invitations')->insert([
            'email' => 'invitee@example.com',
            'email_normalized' => 'invitee@example.com',
            'invited_by_user_id' => $this->adminId(),
        ]));
    }

    public function test_invitation_requires_inviter(): void
    {
        $statusId = $this->createInvitationStatus();

        $this->assertQueryFails(fn () => DB::table('invitations')->insert([
            'email' => 'invitee@example.com',
            'email_normalized' => 'invitee@example.com',
            'status_id' => $statusId,
        ]));
    }

    public function test_token_hash_is_unique(): void
    {
        $invitationId = $this->createInvitation($this->createInvitationStatus());
        $this->createToken($invitationId, 'hash-a');

        $this->assertQueryFails(fn () => $this->createToken($invitationId, 'hash-a'));
    }

    public function test_only_one_active_token_per_invitation(): void
    {
        $invitationId = $this->createInvitation($this->createInvitationStatus());
        $this->createToken($invitationId, 'hash-a');

        $this->assertQueryFails(fn () => $this->createToken($invitationId, 'hash-b'));

        $this->createToken($invitationId, 'hash-c', revokedAt: now());
        $this->addToAssertionCount(1);
    }

    public function test_delivery_deduplication_key_is_unique(): void
    {
        $invitationId = $this->createInvitation($this->createInvitationStatus());
        $statusId = $this->createDeliveryStatus();
        $this->createDelivery($invitationId, $statusId, 'invitation:1');

        $this->assertQueryFails(fn () => $this->createDelivery($invitationId, $statusId, 'invitation:1'));
    }

    public function test_invitation_with_token_history_cannot_be_deleted(): void
    {
        $invitationId = $this->createInvitation($this->createInvitationStatus());
        $this->createToken($invitationId, 'hash-a');

        $this->assertQueryFails(fn () => DB::table('invitations')->where('id', $invitationId)->delete());
    }

    public function test_referenced_statuses_cannot_be_deleted(): void
    {
        $invitationStatusId = $this->createInvitationStatus();
        $invitationId = $this->createInvitation($invitationStatusId);
        $deliveryStatusId = $this->createDeliveryStatus();
        $this->createDelivery($invitationId, $deliveryStatusId, 'invitation:1');

        $this->assertQueryFails(fn () => DB::table('invitation_statuses')->where('id', $invitationStatusId)->delete());
        $this->assertQueryFails(fn () => DB::table('email_delivery_statuses')->where('id', $deliveryStatusId)->delete());
    }

    private function createInvitation(int $statusId, string $email = 'invitee@example.com'): int
    {
        return DB::table('invitations')->insertGetId([
            'email' => $email,
            'email_normalized' => $email,
            'status_id' => $statusId,
            'invited_by_user_id' => $this->adminId(),
        ]);
    }

    private function createToken(int $invitationId, string $hash, $revokedAt = null, $usedAt = null): int
    {
        return DB::table('invitation_tokens')->insertGetId([
            'invitation_id' => $invitationId,
            'token_hash' => $hash,
            'version' => 1,
            'expires_at' => now()->addMonth(),
            'revoked_at' => $revokedAt,
            'used_at' => $usedAt,
        ]);
    }

    private function createDelivery(int $invitationId, int $statusId, string $deduplicationKey): int
    {
        return DB::table('invitation_email_deliveries')->insertGetId([
            'invitation_id' => $invitationId,
            'status_id' => $statusId,
            'recipient_email_snapshot' => 'invitee@example.com',
            'deduplication_key' => $deduplicationKey,
        ]);
    }

    private function createInvitationStatus(): int
    {
        return DB::table('invitation_statuses')->insertGetId([
            'code' => 'PENDING_SEND',
            'label' => 'Menunggu dikirim',
            'is_terminal' => false,
            'display_order' => 1,
        ]);
    }

    private function createDeliveryStatus(): int
    {
        return DB::table('email_delivery_statuses')->insertGetId([
            'code' => 'QUEUED',
            'label' => 'Queued',
        ]);
    }

    private function adminId(): int
    {
        if ($this->adminId !== null) {
            return $this->adminId;
        }

        $this->roleId ??= DB::table('roles')->insertGetId([
            'code' => 'ADMIN',
            'name' => 'Administrator',
        ]);
        $this->userStatusId ??= DB::table('user_statuses')->insertGetId([
            'code' => 'ACTIVE',
            'label' => 'Active',
        ]);

        return $this->adminId = DB::table('users')->insertGetId([
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'email_normalized' => 'admin@example.com',
            'password' => 'hashed-value',
            'role_id' => $this->roleId,
            'status_id' => $this->userStatusId,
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
