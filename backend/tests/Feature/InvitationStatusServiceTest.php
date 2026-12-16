<?php

namespace Tests\Feature;

use App\Exceptions\InvalidInvitationTransitionException;
use App\Models\Invitation;
use App\Models\InvitationStatus;
use App\Models\Role;
use App\Models\User;
use App\Models\UserStatus;
use App\Services\InvitationStatusService;
use Database\Seeders\InvitationStatusSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InvitationStatusServiceTest extends TestCase
{
    use RefreshDatabase;

    private InvitationStatusService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(InvitationStatusSeeder::class);
        $this->service = new InvitationStatusService;
    }

    public function test_pending_send_transitions_to_sent_with_timestamps(): void
    {
        $invitation = $this->makeInvitation('PENDING_SEND');

        $result = $this->service->markSent($invitation);

        $this->assertSame('SENT', $result->status->code);
        $this->assertNotNull($result->first_sent_at);
        $this->assertNotNull($result->last_sent_at);
    }

    public function test_sent_transitions_to_opened_with_first_accessed_at(): void
    {
        $invitation = $this->makeInvitation('SENT');

        $result = $this->service->markOpened($invitation);

        $this->assertSame('OPENED', $result->status->code);
        $this->assertNotNull($result->first_accessed_at);
    }

    public function test_opened_stays_opened_on_repeated_access(): void
    {
        $invitation = $this->makeInvitation('OPENED');
        $originalAccessedAt = $invitation->first_accessed_at;

        $result = $this->service->markOpened($invitation);

        $this->assertSame('OPENED', $result->status->code);
        $this->assertEquals($originalAccessedAt, $result->first_accessed_at);
    }

    public function test_sent_transitions_to_registered(): void
    {
        $invitation = $this->makeInvitation('SENT');

        $result = $this->service->markRegistered($invitation);

        $this->assertSame('REGISTERED', $result->status->code);
        $this->assertNotNull($result->registered_at);
    }

    public function test_opened_transitions_to_registered(): void
    {
        $invitation = $this->makeInvitation('OPENED');

        $result = $this->service->markRegistered($invitation);

        $this->assertSame('REGISTERED', $result->status->code);
        $this->assertNotNull($result->registered_at);
    }

    public function test_non_terminal_statuses_transition_to_expired(): void
    {
        foreach (['PENDING_SEND', 'SENT', 'OPENED'] as $code) {
            $invitation = $this->makeInvitation($code);

            $result = $this->service->markExpired($invitation);

            $this->assertSame('EXPIRED', $result->status->code, "From {$code}");
            $this->assertNotNull($result->expired_at, "From {$code}");
        }
    }

    public function test_registered_never_expires(): void
    {
        $invitation = $this->makeInvitation('REGISTERED');
        $registeredAt = $invitation->registered_at;

        $result = $this->service->markExpired($invitation);

        $this->assertSame('REGISTERED', $result->status->code);
        $this->assertEquals($registeredAt, $result->fresh()->registered_at);
        $this->assertNull($result->fresh()->expired_at);
    }

    public function test_terminal_expired_and_revoked_stay_unchanged_on_expire(): void
    {
        foreach (['EXPIRED', 'REVOKED'] as $code) {
            $invitation = $this->makeInvitation($code);

            $result = $this->service->markExpired($invitation);

            $this->assertSame($code, $result->status->code);
        }
    }

    public function test_non_terminal_statuses_can_be_revoked(): void
    {
        foreach (['PENDING_SEND', 'SENT', 'OPENED'] as $code) {
            $invitation = $this->makeInvitation($code);

            $result = $this->service->revoke($invitation);

            $this->assertSame('REVOKED', $result->status->code, "From {$code}");
            $this->assertNotNull($result->revoked_at, "From {$code}");
        }
    }

    public function test_registered_cannot_be_revoked(): void
    {
        $invitation = $this->makeInvitation('REGISTERED');

        try {
            $this->service->revoke($invitation);
            $this->fail('Expected InvalidInvitationTransitionException.');
        } catch (InvalidInvitationTransitionException $e) {
            $this->assertSame('REGISTERED', $e->fromCode);
            $this->assertSame('REVOKED', $e->toCode);
        }

        $this->assertSame('REGISTERED', $invitation->fresh()->status->code);
    }

    public function test_expired_and_revoked_cannot_be_revoked(): void
    {
        foreach (['EXPIRED', 'REVOKED'] as $code) {
            $invitation = $this->makeInvitation($code);

            $this->expectException(InvalidInvitationTransitionException::class);
            $this->expectExceptionMessage("{$code} -> REVOKED");

            try {
                $this->service->revoke($invitation);
            } finally {
                $this->assertSame($code, $invitation->fresh()->status->code);
            }
        }
    }

    public function test_pending_send_cannot_be_opened_or_registered(): void
    {
        $opened = $this->makeInvitation('PENDING_SEND');
        $registered = $this->makeInvitation('PENDING_SEND');

        try {
            $this->service->markOpened($opened);
            $this->fail('Expected InvalidInvitationTransitionException.');
        } catch (InvalidInvitationTransitionException $e) {
            $this->assertSame('PENDING_SEND -> OPENED', "{$e->fromCode} -> {$e->toCode}");
        }

        try {
            $this->service->markRegistered($registered);
            $this->fail('Expected InvalidInvitationTransitionException.');
        } catch (InvalidInvitationTransitionException $e) {
            $this->assertSame('PENDING_SEND -> REGISTERED', "{$e->fromCode} -> {$e->toCode}");
        }
    }

    public function test_sent_cannot_be_marked_sent_again(): void
    {
        $invitation = $this->makeInvitation('SENT');

        $this->expectException(InvalidInvitationTransitionException::class);
        $this->expectExceptionMessage('SENT -> SENT');

        $this->service->markSent($invitation);
    }

    public function test_missing_target_status_lookup_throws(): void
    {
        $invitation = $this->makeInvitation('PENDING_SEND');
        InvitationStatus::where('code', 'SENT')->delete();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invitation status SENT is not seeded.');

        $this->service->markSent($invitation);
    }

    private function makeInvitation(string $statusCode): Invitation
    {
        $role = Role::firstOrCreate(['code' => 'ADMIN'], ['name' => 'Admin']);
        $status = UserStatus::firstOrCreate(['code' => 'ACTIVE'], ['label' => 'Active']);

        $user = User::firstOrCreate(
            ['email_normalized' => 'admin@example.com'],
            [
                'name' => 'Admin',
                'email' => 'admin@example.com',
                'password' => 'password123',
                'role_id' => $role->id,
                'status_id' => $status->id,
            ],
        );

        $email = uniqid('invitee', true).'@example.com';

        return Invitation::create([
            'email' => $email,
            'email_normalized' => strtolower($email),
            'status_id' => InvitationStatus::where('code', $statusCode)->value('id'),
            'invited_by_user_id' => $user->id,
        ]);
    }
}
