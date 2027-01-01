<?php

namespace Tests\Feature;

use App\Models\GenderOption;
use App\Models\Invitation;
use App\Models\InvitationStatus;
use App\Models\InvitationToken;
use App\Models\Registration;
use App\Models\Role;
use App\Models\User;
use App\Models\UserStatus;
use App\Services\InvitationTokenService;
use App\Support\InvitationResolution;
use App\Support\IssuedInvitationToken;
use Carbon\CarbonImmutable;
use Database\Seeders\GenderOptionSeeder;
use Database\Seeders\InvitationStatusSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserStatusSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class InvitationTokenResolutionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-16T10:00:00+07:00'));

        config([
            'huntbazaar.deadline.override_at' => '2026-12-20T10:00:00+07:00',
            'huntbazaar.deadline.technical_test_received_at' => null,
            'huntbazaar.deadline.timezone' => 'Asia/Jakarta',
            'huntbazaar.invitation.path' => 'invitation',
        ]);

        $this->seed([
            InvitationStatusSeeder::class,
            RoleSeeder::class,
            UserStatusSeeder::class,
            GenderOptionSeeder::class,
        ]);

        $this->admin = $this->createAdmin();

        Route::middleware('invitation.token')
            ->get('/_test/invitation/{token}', function (Request $request) {
                $resolution = $request->attributes->get(InvitationResolution::ATTRIBUTE);

                return response()->json([
                    'state' => $resolution->state,
                    'invitation_id' => $resolution->invitation?->id,
                    'email' => $resolution->invitation?->email,
                    'registration_code' => $resolution->registration?->registration_code,
                    'deadline_at' => $resolution->deadlineAt?->toIso8601String(),
                ]);
            })
            ->name('test.invitation.resolve');
        Route::getRoutes()->refreshNameLookups();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_valid_sent_token_resolves_open_and_marks_invitation_opened_without_consuming_token(): void
    {
        [$invitation, $issued] = $this->createInvitation('SENT');

        $response = $this->get(route('test.invitation.resolve', ['token' => $issued->rawToken]));

        $response->assertOk()
            ->assertJson([
                'state' => InvitationResolution::STATE_OPEN,
                'invitation_id' => $invitation->id,
                'email' => 'invitee@example.com',
                'deadline_at' => '2026-12-20T10:00:00+07:00',
            ]);

        $this->assertSecureHeaders($response);
        $this->assertStringNotContainsString($issued->rawToken, (string) $response->getContent());
        $this->assertStringNotContainsString($issued->token->token_hash, (string) $response->getContent());

        $invitation->refresh()->load('status');
        $token = InvitationToken::findOrFail($issued->token->id);

        $this->assertSame('OPENED', $invitation->status->code);
        $this->assertNotNull($invitation->first_accessed_at);
        $this->assertTrue($invitation->first_accessed_at->equalTo(now()));
        $this->assertNull($token->used_at);
        $this->assertNull($token->revoked_at);
        $this->assertSame(0, Registration::count());
    }

    public function test_repeated_get_keeps_first_accessed_time_and_does_not_mark_registered_or_used(): void
    {
        [$invitation, $issued] = $this->createInvitation('SENT');
        $url = route('test.invitation.resolve', ['token' => $issued->rawToken]);

        $this->get($url)->assertOk();
        $firstAccessedAt = $invitation->fresh()->first_accessed_at;

        Carbon::setTestNow(now()->addMinutes(5));

        $this->get($url)
            ->assertOk()
            ->assertJson(['state' => InvitationResolution::STATE_OPEN]);

        $invitation->refresh()->load('status');
        $token = InvitationToken::findOrFail($issued->token->id);

        $this->assertSame('OPENED', $invitation->status->code);
        $this->assertTrue($invitation->first_accessed_at->equalTo($firstAccessedAt));
        $this->assertNull($token->used_at);
        $this->assertSame(0, Registration::count());
    }

    public function test_pending_send_token_resolves_open_without_marking_opened(): void
    {
        [$invitation, $issued] = $this->createInvitation('PENDING_SEND');

        $this->get(route('test.invitation.resolve', ['token' => $issued->rawToken]))
            ->assertOk()
            ->assertJson(['state' => InvitationResolution::STATE_OPEN]);

        $invitation->refresh()->load('status');

        $this->assertSame('PENDING_SEND', $invitation->status->code);
        $this->assertNull($invitation->first_accessed_at);
    }

    public function test_unknown_token_returns_generic_unavailable_without_invitation_details(): void
    {
        $this->createInvitation('SENT');

        $response = $this->get(route('test.invitation.resolve', ['token' => str_repeat('A', 43)]));

        $response->assertNotFound()
            ->assertSee('Invitation unavailable')
            ->assertDontSee('invitee@example.com')
            ->assertDontSee('<form', false);

        $this->assertSecureHeaders($response);
    }

    public function test_malformed_token_returns_generic_unavailable_without_invitation_details(): void
    {
        $this->createInvitation('SENT');

        $response = $this->get(route('test.invitation.resolve', ['token' => 'not-a-valid-token']));

        $response->assertNotFound()
            ->assertSee('Invitation unavailable')
            ->assertDontSee('invitee@example.com')
            ->assertDontSee('<form', false);

        $this->assertSecureHeaders($response);
    }

    public function test_revoked_token_returns_generic_unavailable(): void
    {
        [$invitation, $issued] = $this->createInvitation('SENT', revoked: true);

        $response = $this->get(route('test.invitation.resolve', ['token' => $issued->rawToken]));

        $response->assertNotFound()
            ->assertSee('Invitation unavailable')
            ->assertDontSee('invitee@example.com');

        $this->assertSecureHeaders($response);
        $this->assertSame('SENT', $invitation->fresh()->status->code);
        $this->assertNotNull($issued->token->fresh()->revoked_at);
    }

    public function test_revoked_invitation_returns_generic_unavailable(): void
    {
        [, $issued] = $this->createInvitation('REVOKED');

        $response = $this->get(route('test.invitation.resolve', ['token' => $issued->rawToken]));

        $response->assertNotFound()
            ->assertSee('Invitation unavailable')
            ->assertDontSee('invitee@example.com');

        $this->assertSecureHeaders($response);
    }

    public function test_expired_token_for_unregistered_invitation_returns_closed_page(): void
    {
        [, $issued] = $this->createInvitation('SENT', tokenExpiresAt: '2026-12-16T09:59:59+07:00');

        $response = $this->get(route('test.invitation.resolve', ['token' => $issued->rawToken]));

        $response->assertStatus(410)
            ->assertSee('Registration closed')
            ->assertDontSee('invitee@example.com')
            ->assertDontSee('<form', false);

        $this->assertSecureHeaders($response);
        $this->assertStringNotContainsString($issued->rawToken, (string) $response->getContent());
    }

    public function test_invitation_status_expired_returns_closed_page(): void
    {
        [, $issued] = $this->createInvitation('EXPIRED');

        $response = $this->get(route('test.invitation.resolve', ['token' => $issued->rawToken]));

        $response->assertStatus(410)
            ->assertSee('Registration closed')
            ->assertDontSee('invitee@example.com');

        $this->assertSecureHeaders($response);
    }

    public function test_deadline_exact_boundary_returns_closed_page(): void
    {
        config(['huntbazaar.deadline.override_at' => '2026-12-16T10:00:00+07:00']);
        [, $issued] = $this->createInvitation('SENT');

        $response = $this->get(route('test.invitation.resolve', ['token' => $issued->rawToken]));

        $response->assertStatus(410)
            ->assertSee('Registration closed')
            ->assertDontSee('invitee@example.com');

        $this->assertSecureHeaders($response);
    }

    public function test_one_second_before_deadline_resolves_open(): void
    {
        config(['huntbazaar.deadline.override_at' => '2026-12-16T10:00:01+07:00']);
        [, $issued] = $this->createInvitation('SENT');

        $this->get(route('test.invitation.resolve', ['token' => $issued->rawToken]))
            ->assertOk()
            ->assertJson([
                'state' => InvitationResolution::STATE_OPEN,
                'deadline_at' => '2026-12-16T10:00:01+07:00',
            ]);
    }

    public function test_registered_invitation_resolves_read_only_confirmation_even_at_deadline(): void
    {
        config(['huntbazaar.deadline.override_at' => '2026-12-16T10:00:00+07:00']);
        [$invitation, $issued] = $this->createInvitation('REGISTERED');
        $registration = $this->createRegistration($invitation);

        $response = $this->get(route('test.invitation.resolve', ['token' => $issued->rawToken]));

        $response->assertOk()
            ->assertJson([
                'state' => InvitationResolution::STATE_REGISTERED,
                'invitation_id' => $invitation->id,
                'registration_code' => $registration->registration_code,
            ]);

        $this->assertSecureHeaders($response);
        $this->assertSame('REGISTERED', $invitation->fresh()->status->code);
        $this->assertNull($invitation->fresh()->first_accessed_at);
        $this->assertSame($registration->registration_code, $registration->fresh()->registration_code);
        $this->assertSame(1, Registration::count());
    }

    public function test_registered_invitation_with_used_token_can_reopen_without_writes(): void
    {
        [$invitation, $issued] = $this->createInvitation('REGISTERED', used: true);
        $registration = $this->createRegistration($invitation);

        $this->get(route('test.invitation.resolve', ['token' => $issued->rawToken]))
            ->assertOk()
            ->assertJson([
                'state' => InvitationResolution::STATE_REGISTERED,
                'registration_code' => $registration->registration_code,
            ]);

        $this->assertSame('REGISTERED', $invitation->fresh()->status->code);
        $this->assertSame(1, Registration::count());
        $this->assertSame($registration->registration_code, $registration->fresh()->registration_code);
    }

    public function test_expired_token_for_registered_invitation_resolves_read_only_confirmation(): void
    {
        [$invitation, $issued] = $this->createInvitation('REGISTERED', tokenExpiresAt: '2026-12-16T09:59:59+07:00');
        $registration = $this->createRegistration($invitation);

        $response = $this->get(route('test.invitation.resolve', ['token' => $issued->rawToken]));

        $response->assertOk()
            ->assertJson([
                'state' => InvitationResolution::STATE_REGISTERED,
                'invitation_id' => $invitation->id,
                'registration_code' => $registration->registration_code,
            ]);

        $this->assertSecureHeaders($response);
        $this->assertStringNotContainsString($issued->rawToken, (string) $response->getContent());
        $this->assertStringNotContainsString($issued->token->token_hash, (string) $response->getContent());

        $invitation->refresh()->load('status');

        $this->assertSame('REGISTERED', $invitation->status->code);
        $this->assertNull($invitation->first_accessed_at);
        $this->assertSame(1, Registration::count());
        $this->assertSame($registration->registration_code, $registration->fresh()->registration_code);
    }

    public function test_revoked_expired_token_for_registered_invitation_is_unavailable(): void
    {
        [$invitation, $issued] = $this->createInvitation(
            'REGISTERED',
            tokenExpiresAt: '2026-12-16T09:59:59+07:00',
            revoked: true,
        );
        $registration = $this->createRegistration($invitation);

        $response = $this->get(route('test.invitation.resolve', ['token' => $issued->rawToken]));

        $response->assertNotFound()
            ->assertSee('Invitation unavailable')
            ->assertDontSee($registration->registration_code)
            ->assertDontSee('invitee@example.com');

        $this->assertSecureHeaders($response);
    }

    public function test_revoked_invitation_with_registration_and_expired_token_is_unavailable(): void
    {
        [$invitation, $issued] = $this->createInvitation(
            'REVOKED',
            tokenExpiresAt: '2026-12-16T09:59:59+07:00',
        );
        $registration = $this->createRegistration($invitation);

        $response = $this->get(route('test.invitation.resolve', ['token' => $issued->rawToken]));

        $response->assertNotFound()
            ->assertSee('Invitation unavailable')
            ->assertDontSee($registration->registration_code)
            ->assertDontSee('invitee@example.com');

        $this->assertSecureHeaders($response);
    }

    public function test_used_token_without_registration_is_unavailable(): void
    {
        [, $issued] = $this->createInvitation('SENT', used: true);

        $this->get(route('test.invitation.resolve', ['token' => $issued->rawToken]))
            ->assertNotFound()
            ->assertSee('Invitation unavailable');
    }

    public function test_missing_deadline_configuration_fails_safely_without_raw_token_or_email(): void
    {
        Log::spy();
        config([
            'huntbazaar.deadline.override_at' => null,
            'huntbazaar.deadline.technical_test_received_at' => null,
        ]);
        [, $issued] = $this->createInvitation('SENT');

        $response = $this->get(route('test.invitation.resolve', ['token' => $issued->rawToken]));

        $response->assertStatus(500)
            ->assertSee('An unexpected error occurred.')
            ->assertDontSee('invitee@example.com')
            ->assertDontSee($issued->rawToken)
            ->assertDontSee($issued->token->token_hash);

        $this->assertSecureHeaders($response);
        Log::shouldNotHaveReceived('warning');
        Log::shouldNotHaveReceived('info');
    }

    public function test_resolution_does_not_log_raw_token_or_hash_on_success(): void
    {
        Log::spy();
        [, $issued] = $this->createInvitation('SENT');

        $this->get(route('test.invitation.resolve', ['token' => $issued->rawToken]))
            ->assertOk();

        Log::shouldHaveReceived('withContext')
            ->once()
            ->withArgs(fn (array $context): bool => array_keys($context) === ['request_id']);
        Log::shouldNotHaveReceived('error');
        Log::shouldNotHaveReceived('warning');
        Log::shouldNotHaveReceived('info');
        Log::shouldNotHaveReceived('debug');
    }

    public function test_unavailable_and_closed_responses_do_not_echo_token_or_hash_or_redirect(): void
    {
        $unknown = str_repeat('A', 43);

        $unavailable = $this->get(route('test.invitation.resolve', ['token' => $unknown]));

        $unavailable->assertNotFound()
            ->assertDontSee($unknown)
            ->assertHeaderMissing('Location');
        $this->assertSecureHeaders($unavailable);

        [, $expiredIssued] = $this->createInvitation('SENT', tokenExpiresAt: '2026-12-16T09:59:59+07:00');
        $hash = InvitationTokenService::hash($expiredIssued->rawToken);

        $closed = $this->get(route('test.invitation.resolve', ['token' => $expiredIssued->rawToken]));

        $closed->assertStatus(410)
            ->assertDontSee($expiredIssued->rawToken)
            ->assertDontSee($hash)
            ->assertHeaderMissing('Location');
        $this->assertSecureHeaders($closed);
    }

    private function assertSecureHeaders(TestResponse $response): void
    {
        $response->assertHeader('Referrer-Policy', 'no-referrer');
        $cacheControl = (string) $response->headers->get('Cache-Control');

        $this->assertStringContainsString('private', $cacheControl);
        $this->assertStringContainsString('no-store', $cacheControl);
    }

    /**
     * @return array{0: Invitation, 1: IssuedInvitationToken}
     */
    private function createInvitation(
        string $statusCode,
        ?string $tokenExpiresAt = null,
        bool $used = false,
        bool $revoked = false,
    ): array {
        $status = InvitationStatus::where('code', $statusCode)->firstOrFail();

        $invitation = Invitation::create([
            'email' => 'invitee@example.com',
            'email_normalized' => 'invitee@example.com',
            'status_id' => $status->id,
            'invited_by_user_id' => $this->admin->id,
        ]);

        $issued = app(InvitationTokenService::class)->issue(
            $invitation,
            CarbonImmutable::parse($tokenExpiresAt ?? '2026-12-20T10:00:00+07:00'),
        );

        if ($used) {
            $issued->token->forceFill(['used_at' => now()])->save();
        }

        if ($revoked) {
            $issued->token->forceFill(['revoked_at' => now()])->save();
        }

        return [$invitation->fresh(), $issued];
    }

    private function createRegistration(Invitation $invitation): Registration
    {
        $gender = GenderOption::where('code', 'MALE')->firstOrFail();

        return Registration::create([
            'invitation_id' => $invitation->id,
            'registration_code' => 'HBZ-26-ABC123',
            'full_name' => 'Invitee Name',
            'birth_date' => '1995-05-21',
            'gender_option_id' => $gender->id,
            'registered_at' => now(),
        ]);
    }

    private function createAdmin(): User
    {
        $role = Role::where('code', 'ADMIN')->firstOrFail();
        $status = UserStatus::where('code', 'ACTIVE')->firstOrFail();

        $user = new User([
            'name' => 'Admin User',
            'email' => 'admin@example.com',
            'email_normalized' => 'admin@example.com',
            'password' => 'password123',
            'role_id' => $role->id,
            'status_id' => $status->id,
        ]);
        $user->save();

        return $user;
    }
}
