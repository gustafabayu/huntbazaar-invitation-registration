<?php

namespace Tests\Feature;

use App\Models\Invitation;
use App\Models\InvitationStatus;
use App\Models\InvitationToken;
use App\Models\Role;
use App\Models\User;
use App\Models\UserStatus;
use App\Services\InvitationTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InvitationTokenServiceTest extends TestCase
{
    use RefreshDatabase;

    private InvitationTokenService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new InvitationTokenService;
    }

    public function test_issue_generates_url_safe_raw_token_and_stores_hash_only(): void
    {
        $invitation = $this->createInvitation();
        $expiresAt = now()->addMonth();

        $issued = $this->service->issue($invitation, $expiresAt);

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $issued->rawToken);
        $this->assertSame(hash('sha256', $issued->rawToken), $issued->token->token_hash);
        $this->assertNotSame($issued->rawToken, $issued->token->token_hash);
        $this->assertSame(1, $issued->token->version);
        $this->assertSame($expiresAt->timestamp, $issued->token->expires_at->timestamp);
        $this->assertSame($invitation->id, $issued->token->invitation_id);
    }

    public function test_raw_token_is_not_persisted_anywhere(): void
    {
        $invitation = $this->createInvitation();

        $issued = $this->service->issue($invitation, now()->addMonth());

        $stored = InvitationToken::findOrFail($issued->token->id);

        $this->assertSame(hash('sha256', $issued->rawToken), $stored->token_hash);
        $this->assertStringNotContainsString($issued->rawToken, (string) $stored->token_hash);
        $this->assertArrayNotHasKey('token_hash', $stored->toArray());
    }

    public function test_resolve_returns_active_token(): void
    {
        $invitation = $this->createInvitation();
        $issued = $this->service->issue($invitation, now()->addMonth());

        $resolved = $this->service->resolve($issued->rawToken);

        $this->assertNotNull($resolved);
        $this->assertSame($issued->token->id, $resolved->id);
    }

    public function test_resolve_unknown_token_returns_null(): void
    {
        $this->assertNull($this->service->resolve('unknown-token-value'));
    }

    public function test_resolve_empty_token_returns_null(): void
    {
        $this->assertNull($this->service->resolve(''));
    }

    public function test_resolve_used_token_returns_null(): void
    {
        $invitation = $this->createInvitation();
        $issued = $this->service->issue($invitation, now()->addMonth());

        $issued->token->forceFill(['used_at' => now()])->save();

        $this->assertNull($this->service->resolve($issued->rawToken));
    }

    public function test_resolve_revoked_token_returns_null(): void
    {
        $invitation = $this->createInvitation();
        $issued = $this->service->issue($invitation, now()->addMonth());

        $this->service->revoke($issued->token);

        $this->assertNull($this->service->resolve($issued->rawToken));
    }

    public function test_resolve_expired_token_returns_null(): void
    {
        $invitation = $this->createInvitation();
        $issued = $this->service->issue($invitation, now()->subSecond());

        $this->assertNull($this->service->resolve($issued->rawToken));
    }

    public function test_revoke_sets_revoked_at(): void
    {
        $invitation = $this->createInvitation();
        $issued = $this->service->issue($invitation, now()->addMonth());

        $this->service->revoke($issued->token);

        $this->assertNotNull($issued->token->fresh()->revoked_at);
    }

    public function test_version_increments_after_previous_token_revoked(): void
    {
        $invitation = $this->createInvitation();
        $first = $this->service->issue($invitation, now()->addMonth());
        $this->service->revoke($first->token);

        $second = $this->service->issue($invitation, now()->addMonth());

        $this->assertSame(2, $second->token->version);
    }

    public function test_collision_is_retried_with_a_new_token(): void
    {
        $otherInvitation = $this->createInvitation('other@example.com');
        InvitationToken::create([
            'invitation_id' => $otherInvitation->id,
            'token_hash' => hash('sha256', 'collision-token'),
            'version' => 1,
            'expires_at' => now()->addMonth(),
        ]);

        $sequence = ['collision-token', 'fresh-token'];
        $service = new InvitationTokenService(function () use (&$sequence): string {
            return array_shift($sequence);
        });

        $invitation = $this->createInvitation('target@example.com');
        $issued = $service->issue($invitation, now()->addMonth());

        $this->assertSame('fresh-token', $issued->rawToken);
        $this->assertSame(hash('sha256', 'fresh-token'), $issued->token->token_hash);
    }

    private function createInvitation(string $email = 'invitee@example.com'): Invitation
    {
        $role = Role::firstOrCreate(['code' => 'ADMIN'], ['name' => 'Admin']);
        $userStatus = UserStatus::firstOrCreate(['code' => 'ACTIVE'], ['label' => 'Active']);
        $invitationStatus = InvitationStatus::firstOrCreate(
            ['code' => 'PENDING'],
            ['label' => 'Pending', 'display_order' => 1],
        );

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

        return Invitation::create([
            'email' => $email,
            'email_normalized' => strtolower($email),
            'status_id' => $invitationStatus->id,
            'invited_by_user_id' => $user->id,
        ]);
    }
}
