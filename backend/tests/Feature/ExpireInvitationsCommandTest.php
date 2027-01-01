<?php

namespace Tests\Feature;

use App\Models\Invitation;
use App\Models\InvitationStatus;
use App\Models\Role;
use App\Models\User;
use App\Models\UserStatus;
use Database\Seeders\InvitationStatusSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ExpireInvitationsCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-20T10:00:00+07:00'));

        config([
            'huntbazaar.deadline.override_at' => '2026-12-20T10:00:00+07:00',
            'huntbazaar.deadline.technical_test_received_at' => null,
            'huntbazaar.deadline.timezone' => 'Asia/Jakarta',
        ]);

        $this->seed(InvitationStatusSeeder::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_before_deadline_no_invitation_is_expired(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-20T09:59:59+07:00'));

        $invitations = [
            'PENDING_SEND' => $this->makeInvitation('PENDING_SEND'),
            'SENT' => $this->makeInvitation('SENT'),
            'OPENED' => $this->makeInvitation('OPENED'),
        ];

        $this->artisan('huntbazaar:expire-invitations')
            ->expectsOutput('Registration deadline has not been reached. No invitations expired.')
            ->assertExitCode(0);

        foreach ($invitations as $code => $invitation) {
            $fresh = $invitation->fresh();
            $this->assertSame($code, $fresh->status->code);
            $this->assertNull($fresh->expired_at);
        }
    }

    public function test_at_deadline_non_terminal_invitations_expire_and_terminal_states_are_untouched(): void
    {
        $nonTerminal = [
            'PENDING_SEND' => $this->makeInvitation('PENDING_SEND'),
            'SENT' => $this->makeInvitation('SENT'),
            'OPENED' => $this->makeInvitation('OPENED'),
        ];

        $registeredAt = Carbon::parse('2026-12-19T08:00:00+07:00');
        $registered = $this->makeInvitation('REGISTERED', ['registered_at' => $registeredAt]);

        $previousExpiredAt = Carbon::parse('2026-12-18T08:00:00+07:00');
        $expired = $this->makeInvitation('EXPIRED', ['expired_at' => $previousExpiredAt]);

        $revokedAt = Carbon::parse('2026-12-17T08:00:00+07:00');
        $revoked = $this->makeInvitation('REVOKED', ['revoked_at' => $revokedAt]);

        $this->artisan('huntbazaar:expire-invitations')
            ->expectsOutput('Expired 3 invitation(s).')
            ->assertExitCode(0);

        foreach ($nonTerminal as $code => $invitation) {
            $fresh = $invitation->fresh();
            $this->assertSame('EXPIRED', $fresh->status->code, "From {$code}");
            $this->assertTrue($fresh->expired_at->equalTo(now()), "From {$code}");
        }

        $registeredFresh = $registered->fresh();
        $this->assertSame('REGISTERED', $registeredFresh->status->code);
        $this->assertNull($registeredFresh->expired_at);
        $this->assertTrue($registeredFresh->registered_at->equalTo($registeredAt));

        $expiredFresh = $expired->fresh();
        $this->assertSame('EXPIRED', $expiredFresh->status->code);
        $this->assertTrue($expiredFresh->expired_at->equalTo($previousExpiredAt));

        $revokedFresh = $revoked->fresh();
        $this->assertSame('REVOKED', $revokedFresh->status->code);
        $this->assertNull($revokedFresh->expired_at);
        $this->assertTrue($revokedFresh->revoked_at->equalTo($revokedAt));
    }

    public function test_command_is_idempotent(): void
    {
        $invitation = $this->makeInvitation('SENT');

        $this->artisan('huntbazaar:expire-invitations')
            ->expectsOutput('Expired 1 invitation(s).')
            ->assertExitCode(0);

        $firstExpiredAt = $invitation->fresh()->expired_at;

        Carbon::setTestNow(Carbon::parse('2026-12-20T10:05:00+07:00'));

        $this->artisan('huntbazaar:expire-invitations')
            ->expectsOutput('Expired 0 invitation(s).')
            ->assertExitCode(0);

        $fresh = $invitation->fresh();
        $this->assertSame('EXPIRED', $fresh->status->code);
        $this->assertTrue($fresh->expired_at->equalTo($firstExpiredAt));
    }

    public function test_unconfigured_deadline_fails_without_changing_invitations(): void
    {
        config([
            'huntbazaar.deadline.override_at' => null,
            'huntbazaar.deadline.technical_test_received_at' => null,
        ]);

        $invitation = $this->makeInvitation('SENT');

        $this->artisan('huntbazaar:expire-invitations')
            ->expectsOutput('Registration deadline is not configured.')
            ->assertExitCode(1);

        $fresh = $invitation->fresh();
        $this->assertSame('SENT', $fresh->status->code);
        $this->assertNull($fresh->expired_at);
    }

    public function test_expiry_command_is_scheduled_every_minute(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event): bool => str_contains((string) $event->command, 'huntbazaar:expire-invitations'));

        $this->assertNotNull($event, 'huntbazaar:expire-invitations is not registered with the scheduler.');
        $this->assertSame('* * * * *', $event->expression);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeInvitation(string $statusCode, array $attributes = []): Invitation
    {
        $role = Role::firstOrCreate(['code' => 'ADMIN'], ['name' => 'Admin']);
        $userStatus = UserStatus::firstOrCreate(['code' => 'ACTIVE'], ['label' => 'Active']);

        $user = User::firstOrCreate(
            ['email_normalized' => 'admin@example.com'],
            [
                'name' => 'Admin',
                'email' => 'admin@example.com',
                'password' => 'password123',
                'role_id' => $role->id,
                'status_id' => $userStatus->id,
            ],
        );

        $email = uniqid('invitee', true).'@example.com';

        return Invitation::create([
            'email' => $email,
            'email_normalized' => strtolower($email),
            'status_id' => InvitationStatus::where('code', $statusCode)->value('id'),
            'invited_by_user_id' => $user->id,
            ...$attributes,
        ]);
    }
}
