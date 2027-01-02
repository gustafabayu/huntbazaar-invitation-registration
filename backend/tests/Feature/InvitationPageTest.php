<?php

namespace Tests\Feature;

use App\Models\Designer;
use App\Models\GenderOption;
use App\Models\Invitation;
use App\Models\InvitationStatus;
use App\Models\Notification;
use App\Models\Registration;
use App\Models\Role;
use App\Models\User;
use App\Models\UserStatus;
use App\Services\InvitationTokenService;
use App\Support\IssuedInvitationToken;
use Carbon\CarbonImmutable;
use Database\Seeders\GenderOptionSeeder;
use Database\Seeders\InvitationStatusSeeder;
use Database\Seeders\NotificationStatusSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserStatusSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class InvitationPageTest extends TestCase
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
            'huntbazaar.event.name' => 'HUNTBAZAAR',
            'huntbazaar.event.date' => '2026-12-12',
            'huntbazaar.event.timezone' => 'Asia/Jakarta',
        ]);

        $this->seed([
            InvitationStatusSeeder::class,
            RoleSeeder::class,
            UserStatusSeeder::class,
            GenderOptionSeeder::class,
            NotificationStatusSeeder::class,
        ]);

        $this->admin = $this->createAdmin();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_valid_token_renders_invitation_page_with_read_only_email_and_event_details(): void
    {
        [$invitation, $issued] = $this->createInvitation('SENT');
        $url = route('invitation.show', ['token' => $issued->rawToken]).'?email=attacker@example.com';

        $response = $this->get($url);

        $response->assertOk()
            ->assertSee('HUNTBAZAAR')
            ->assertSee('Invitation registration')
            ->assertSee('December 12, 2026')
            ->assertSee('2026-12-12', false)
            ->assertSee('Registration closes')
            ->assertSee('2026-12-20', false)
            ->assertSee('value="invitee@example.com"', false)
            ->assertSee('readonly', false)
            ->assertDontSee('attacker@example.com')
            ->assertDontSee('name="email"', false)
            ->assertSee('name="_token"', false)
            ->assertSee('name="full_name"', false)
            ->assertSee('name="birth_date"', false)
            ->assertDontSee($issued->rawToken)
            ->assertDontSee($issued->token->token_hash)
            ->assertDontSee('https://')
            ->assertDontSee('huntstreet.com');

        preg_match_all('#https?://[^\s"\'<>]+#', (string) $response->getContent(), $matches);
        $appUrl = rtrim((string) config('app.url'), '/').'/';
        foreach ($matches[0] as $url) {
            $this->assertStringStartsWith($appUrl, $url);
        }

        $this->assertSecureHeaders($response);

        $invitation->refresh()->load('status');
        $this->assertSame('OPENED', $invitation->status->code);
        $this->assertNotNull($invitation->first_accessed_at);
        $this->assertNull($issued->token->fresh()->used_at);
        $this->assertSame(0, Registration::count());
    }

    public function test_open_invitation_page_exposes_server_anchored_countdown_data(): void
    {
        [, $issued] = $this->createInvitation('SENT');

        $response = $this->get(route('invitation.show', ['token' => $issued->rawToken]));

        $response->assertOk()
            ->assertSee('Time remaining')
            ->assertSee('data-countdown-root', false)
            ->assertSee('data-target-date="2026-12-20T10:00:00+07:00"', false)
            ->assertSee('data-server-now="2026-12-16T10:00:00+07:00"', false)
            ->assertDontSee(':target-date', false)
            ->assertDontSee(':server-now', false);

        $this->assertSecureHeaders($response);
    }

    public function test_registered_invitation_renders_read_only_confirmation_with_same_code_for_expired_token(): void
    {
        [$invitation, $issued] = $this->createInvitation(
            'REGISTERED',
            tokenExpiresAt: '2026-12-16T09:59:59+07:00',
        );
        $registration = $this->createRegistration($invitation);

        $response = $this->get(route('invitation.show', ['token' => $issued->rawToken]));

        $response->assertOk()
            ->assertSee('Registration confirmed')
            ->assertSee('You are registered')
            ->assertSee($registration->registration_code)
            ->assertSee('December 12, 2026')
            ->assertDontSee('<form', false)
            ->assertDontSee('<input', false)
            ->assertDontSee('birth_date')
            ->assertDontSee('invitee@example.com')
            ->assertDontSee($issued->rawToken)
            ->assertDontSee($issued->token->token_hash);

        $this->assertSecureHeaders($response);

        $invitation->refresh()->load('status');
        $this->assertSame('REGISTERED', $invitation->status->code);
        $this->assertNull($invitation->first_accessed_at);
        $this->assertSame(1, Registration::count());
        $this->assertSame($registration->registration_code, $registration->fresh()->registration_code);
    }

    public function test_valid_post_registration_redirects_to_confirmation_with_code(): void
    {
        [$invitation, $issued] = $this->createInvitation('SENT');

        $gender = GenderOption::where('code', 'MALE')->firstOrFail();
        $designer = Designer::create([
            'name' => 'Active Designer',
            'normalized_name' => 'active-designer',
            'slug' => 'active-designer',
            'source_url' => 'https://www.huntstreet.com/designer',
            'source_synced_at' => '2026-12-20T22:36:15+07:00',
            'is_active' => true,
        ]);

        $response = $this->post(route('invitation.store', ['token' => $issued->rawToken]), [
            'full_name' => 'Trần Anh Đức',
            'birth_date' => '1995-05-21',
            'gender_option_id' => $gender->id,
            'designers' => [$designer->id],
        ]);

        $response->assertRedirect(route('invitation.show', ['token' => $issued->rawToken]));

        $this->get(route('invitation.show', ['token' => $issued->rawToken]))
            ->assertOk()
            ->assertSee('Registration confirmed')
            ->assertSee('You are registered')
            ->assertSee($invitation->fresh()->registration->registration_code)
            ->assertDontSee('<form', false);

        $this->assertSame(1, Registration::count());
        $this->assertSame(1, Notification::count());
    }

    public function test_reopen_after_registration_shows_same_code_no_extra_notification(): void
    {
        [$invitation, $issued] = $this->createInvitation('SENT');

        $gender = GenderOption::where('code', 'MALE')->firstOrFail();
        $designer = Designer::create([
            'name' => 'Active Designer',
            'normalized_name' => 'active-designer',
            'slug' => 'active-designer',
            'source_url' => 'https://www.huntstreet.com/designer',
            'source_synced_at' => '2026-12-20T22:36:15+07:00',
            'is_active' => true,
        ]);

        $this->post(route('invitation.store', ['token' => $issued->rawToken]), [
            'full_name' => 'Trần Anh Đức',
            'birth_date' => '1995-05-21',
            'gender_option_id' => $gender->id,
            'designers' => [$designer->id],
        ]);

        $code = $invitation->fresh()->registration->registration_code;

        $response = $this->get(route('invitation.show', ['token' => $issued->rawToken]));

        $response->assertOk()
            ->assertSee('Registration confirmed')
            ->assertSee($code)
            ->assertDontSee('<form', false)
            ->assertDontSee('birth_date');

        // Reopen does not create a second registration or notification.
        $this->assertSame(1, Registration::count());
        $this->assertSame(1, Notification::count());
        $this->assertSame($code, $invitation->fresh()->registration->registration_code);
    }

    public function test_post_registration_with_validation_errors_returns_to_form(): void
    {
        [$invitation, $issued] = $this->createInvitation('SENT');

        $this->get(route('invitation.show', ['token' => $issued->rawToken]));

        $response = $this->post(route('invitation.store', ['token' => $issued->rawToken]), []);

        $response->assertRedirect(route('invitation.show', ['token' => $issued->rawToken]));

        $this->get(route('invitation.show', ['token' => $issued->rawToken]))
            ->assertOk()
            ->assertSee('The full name field is required.')
            ->assertSee('Invitation registration')
            ->assertSee('name="full_name"', false)
            ->assertSee('<form', false);

        $this->assertSame(0, Registration::count());
    }

    public function test_concurrent_post_registration_does_not_create_duplicate(): void
    {
        [$invitation, $issued] = $this->createInvitation('SENT');

        $gender = GenderOption::where('code', 'MALE')->firstOrFail();
        $designer = Designer::create([
            'name' => 'Active Designer',
            'normalized_name' => 'active-designer',
            'slug' => 'active-designer',
            'source_url' => 'https://www.huntstreet.com/designer',
            'source_synced_at' => '2026-12-20T22:36:15+07:00',
            'is_active' => true,
        ]);

        $this->post(route('invitation.store', ['token' => $issued->rawToken]), [
            'full_name' => 'First',
            'birth_date' => '1990-01-01',
            'gender_option_id' => $gender->id,
            'designers' => [$designer->id],
        ]);

        $this->post(route('invitation.store', ['token' => $issued->rawToken]), [
            'full_name' => 'Second',
            'birth_date' => '1991-02-02',
            'gender_option_id' => $gender->id,
            'designers' => [$designer->id],
        ]);

        $this->assertSame(1, Registration::count());
        $this->assertSame(1, Notification::count());
    }

    public function test_event_name_and_date_are_rendered_from_current_configuration(): void
    {
        [, $issued] = $this->createInvitation('SENT');
        config([
            'huntbazaar.event.name' => 'HUNTBAZAAR 2027',
            'huntbazaar.event.date' => '2027-01-05',
        ]);

        $response = $this->get(route('invitation.show', ['token' => $issued->rawToken]));

        $response->assertOk()
            ->assertSee('HUNTBAZAAR 2027')
            ->assertSee('January 5, 2027')
            ->assertSee('datetime="2027-01-05"', false)
            ->assertDontSee('December 12, 2026')
            ->assertDontSee('2026-12-12');

        $this->assertSecureHeaders($response);
    }

    public function test_event_date_does_not_close_registration(): void
    {
        [$invitation, $issued] = $this->createInvitation('SENT');
        config(['huntbazaar.event.date' => '2020-01-01']);

        $response = $this->get(route('invitation.show', ['token' => $issued->rawToken]));

        $response->assertOk()
            ->assertSee('Invitation registration')
            ->assertSee('January 1, 2020')
            ->assertDontSee('Registration closed');

        $invitation->refresh()->load('status');
        $this->assertSame('OPENED', $invitation->status->code);
    }

    public function test_invalid_event_date_returns_generic_error_with_secure_headers(): void
    {
        [, $issued] = $this->createInvitation('SENT');
        config(['huntbazaar.event.date' => '2026-02-31']);

        $response = $this->get(route('invitation.show', ['token' => $issued->rawToken]));

        $response->assertStatus(500)
            ->assertSee('An unexpected error occurred.')
            ->assertDontSee('invitee@example.com')
            ->assertDontSee($issued->rawToken)
            ->assertDontSee($issued->token->token_hash);

        $this->assertSecureHeaders($response);
    }

    public function test_unknown_token_returns_generic_unavailable_on_live_route(): void
    {
        $this->createInvitation('SENT');

        $response = $this->get(route('invitation.show', ['token' => str_repeat('A', 43)]));

        $response->assertNotFound()
            ->assertSee('Invitation unavailable')
            ->assertDontSee('invitee@example.com')
            ->assertDontSee('<form', false);

        $this->assertSecureHeaders($response);
    }

    public function test_expired_unregistered_token_returns_closed_page_on_live_route(): void
    {
        [, $issued] = $this->createInvitation('SENT', tokenExpiresAt: '2026-12-16T09:59:59+07:00');

        $response = $this->get(route('invitation.show', ['token' => $issued->rawToken]));

        $response->assertStatus(410)
            ->assertSee('Registration closed')
            ->assertDontSee('invitee@example.com')
            ->assertDontSee($issued->rawToken);

        $this->assertSecureHeaders($response);
    }

    public function test_missing_deadline_configuration_returns_generic_error_with_secure_headers(): void
    {
        config([
            'huntbazaar.deadline.override_at' => null,
            'huntbazaar.deadline.technical_test_received_at' => null,
        ]);
        [, $issued] = $this->createInvitation('SENT');

        $response = $this->get(route('invitation.show', ['token' => $issued->rawToken]));

        $response->assertStatus(500)
            ->assertSee('An unexpected error occurred.')
            ->assertDontSee('invitee@example.com')
            ->assertDontSee($issued->rawToken)
            ->assertDontSee($issued->token->token_hash);

        $this->assertSecureHeaders($response);
    }

    public function test_before_deadline_shows_open_registration_page(): void
    {
        config(['huntbazaar.deadline.override_at' => '2026-12-25T10:00:00+07:00']);

        [, $issued] = $this->createInvitation('SENT');

        $response = $this->get(route('invitation.show', ['token' => $issued->rawToken]));

        $response->assertOk()
            ->assertSee('Invitation registration')
            ->assertSee('Registration closes')
            ->assertSee('name="full_name"', false)
            ->assertDontSee('Registration closed');

        $this->assertSecureHeaders($response);
    }

    public function test_deadline_passed_shows_closed_page_on_live_route(): void
    {
        config(['huntbazaar.deadline.override_at' => '2026-12-10T10:00:00+07:00']);

        [, $issued] = $this->createInvitation('SENT', '2026-12-20T10:00:00+07:00');

        $response = $this->get(route('invitation.show', ['token' => $issued->rawToken]));

        $response->assertStatus(410)
            ->assertSee('Registration closed')
            ->assertDontSee('invitee@example.com')
            ->assertDontSee('<form', false)
            ->assertDontSee('name="full_name"', false);

        $this->assertSecureHeaders($response);
    }

    public function test_deadline_equality_boundary_shows_closed_page(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-20T10:00:00+07:00'));
        config(['huntbazaar.deadline.override_at' => '2026-12-20T10:00:00+07:00']);

        [, $issued] = $this->createInvitation('SENT', '2026-12-21T10:00:00+07:00');

        $response = $this->get(route('invitation.show', ['token' => $issued->rawToken]));

        $response->assertStatus(410)
            ->assertSee('Registration closed');

        $this->assertSecureHeaders($response);
    }

    public function test_post_after_deadline_is_rejected_on_live_route(): void
    {
        config(['huntbazaar.deadline.override_at' => '2026-12-10T10:00:00+07:00']);

        [$invitation, $issued] = $this->createInvitation('SENT');

        $gender = GenderOption::where('code', 'MALE')->firstOrFail();
        $designer = Designer::create([
            'name' => 'Active Designer',
            'normalized_name' => 'active-designer',
            'slug' => 'active-designer',
            'source_url' => 'https://www.huntstreet.com/designer',
            'source_synced_at' => '2026-12-20T22:36:15+07:00',
            'is_active' => true,
        ]);

        $response = $this->post(route('invitation.store', ['token' => $issued->rawToken]), [
            'full_name' => 'First',
            'birth_date' => '1990-01-01',
            'gender_option_id' => $gender->id,
            'designers' => [$designer->id],
        ]);

        $response->assertStatus(410)->assertSee('Registration closed');

        $this->assertSame(0, Registration::count());
        $this->assertNull($invitation->fresh()->registered_at);
    }

    public function test_token_lookup_is_rate_limited(): void
    {
        [, $issued] = $this->createInvitation('SENT');
        $url = route('invitation.show', ['token' => $issued->rawToken]);

        for ($i = 0; $i < 60; $i++) {
            $this->get($url)->assertOk();
        }

        $response = $this->get($url);

        $response->assertStatus(429)
            ->assertDontSee('invitee@example.com')
            ->assertDontSee($issued->rawToken)
            ->assertDontSee($issued->token->token_hash);

        $this->assertSecureHeaders($response);
    }

    public function test_gender_selector_lists_only_active_options_in_display_order(): void
    {
        [, $issued] = $this->createInvitation('SENT');

        $female = GenderOption::where('code', 'FEMALE')->firstOrFail();
        $male = GenderOption::where('code', 'MALE')->firstOrFail();
        $female->update(['display_order' => 1]);
        $male->update(['display_order' => 2]);

        $inactive = GenderOption::create([
            'code' => 'OTHER',
            'label' => 'Prefer not to say',
            'is_active' => false,
            'display_order' => 0,
        ]);

        $response = $this->get(route('invitation.show', ['token' => $issued->rawToken]));

        $response->assertOk()
            ->assertSee('Gender')
            ->assertSee('name="gender_option_id"', false)
            ->assertSee('type="radio"', false)
            ->assertSeeInOrder([
                'id="gender-option-'.$female->id.'"',
                'Female',
                'id="gender-option-'.$male->id.'"',
                'Male',
            ])
            ->assertDontSee('Prefer not to say')
            ->assertDontSee('id="gender-option-'.$inactive->id.'"', false);
    }

    public function test_gender_selector_preserves_old_selection(): void
    {
        [, $issued] = $this->createInvitation('SENT');
        $female = GenderOption::where('code', 'FEMALE')->firstOrFail();
        $male = GenderOption::where('code', 'MALE')->firstOrFail();

        $response = $this->withSession([
            '_old_input' => ['gender_option_id' => $female->id],
        ])->get(route('invitation.show', ['token' => $issued->rawToken]));

        $response->assertOk();
        $html = (string) $response->getContent();

        $this->assertMatchesRegularExpression(
            '/<input[^>]*id="gender-option-'.$female->id.'"[^>]*checked[^>]*>/s',
            $html,
        );
        $this->assertDoesNotMatchRegularExpression(
            '/<input[^>]*id="gender-option-'.$male->id.'"[^>]*checked[^>]*>/s',
            $html,
        );
    }

    public function test_gender_selector_shows_unavailable_hint_when_no_active_options_exist(): void
    {
        [, $issued] = $this->createInvitation('SENT');
        GenderOption::query()->update(['is_active' => false]);

        $response = $this->get(route('invitation.show', ['token' => $issued->rawToken]));

        $response->assertOk()
            ->assertSee('Gender options are currently unavailable.')
            ->assertDontSee('name="gender_option_id"', false);
    }

    public function test_designer_multi_select_lists_only_active_designers(): void
    {
        [, $issued] = $this->createInvitation('SENT');

        Designer::create([
            'name' => 'Hermès',
            'normalized_name' => 'hermes',
            'slug' => 'hermes',
            'source_url' => 'https://www.huntstreet.com/designer',
            'source_synced_at' => '2026-12-20T22:36:15+07:00',
            'is_active' => true,
        ]);
        Designer::create([
            'name' => 'AMOUAGE',
            'normalized_name' => 'amouage',
            'slug' => 'amouage',
            'source_url' => 'https://www.huntstreet.com/designer',
            'source_synced_at' => '2026-12-20T22:36:15+07:00',
            'is_active' => true,
        ]);
        Designer::create([
            'name' => 'Inactive Designer',
            'normalized_name' => 'inactive-designer',
            'slug' => 'inactive-designer',
            'source_url' => 'https://www.huntstreet.com/designer',
            'source_synced_at' => '2026-12-20T22:36:15+07:00',
            'is_active' => false,
        ]);

        $response = $this->get(route('invitation.show', ['token' => $issued->rawToken]));

        $response->assertOk()
            ->assertSee('Favorite designers')
            ->assertSee('name="designers[]"', false)
            ->assertSee('Hermès')
            ->assertSee('AMOUAGE')
            ->assertDontSee('Inactive Designer')
            ->assertDontSee('No designers available at the moment.')
            ->assertDontSee($issued->rawToken)
            ->assertDontSee($issued->token->token_hash);

        $this->assertSecureHeaders($response);
    }

    public function test_designer_multi_select_shows_empty_hint_when_no_active_designers(): void
    {
        [, $issued] = $this->createInvitation('SENT');

        $response = $this->get(route('invitation.show', ['token' => $issued->rawToken]));

        $response->assertOk()
            ->assertSee('Favorite designers')
            ->assertSee('No designers available at the moment.')
            ->assertDontSee('name="designers[]"', false);

        $this->assertSecureHeaders($response);
    }

    public function test_adversarial_values_are_output_encoded_on_invitation_page(): void
    {
        config(['huntbazaar.event.name' => '<script>alert("event")</script>']);

        Designer::create([
            'name' => '<img src=x onerror=alert(1)>',
            'normalized_name' => 'xss-designer',
            'slug' => 'xss-designer',
            'source_url' => 'https://www.huntstreet.com/designer',
            'source_synced_at' => '2026-12-20T22:36:15+07:00',
            'is_active' => true,
        ]);

        [, $issued] = $this->createInvitation('SENT', email: '"><script>alert(2)</script>@example.com');

        $response = $this->get(route('invitation.show', ['token' => $issued->rawToken]));

        $response->assertOk()
            ->assertDontSee('<script>alert("event")</script>', false)
            ->assertDontSee('<img src=x onerror=alert(1)>', false)
            ->assertDontSee('<script>alert(2)</script>', false)
            ->assertSee('&lt;script&gt;alert(&quot;event&quot;)&lt;/script&gt;', false)
            ->assertSee('&lt;img src=x onerror=alert(1)&gt;', false);

        $this->assertSecureHeaders($response);
    }

    public function test_sql_injection_style_token_is_rejected_without_leaking_invitation(): void
    {
        $this->createInvitation('SENT');

        $response = $this->get(route('invitation.show', ['token' => "' OR 1=1 --"]));

        $response->assertNotFound()
            ->assertSee('Invitation unavailable')
            ->assertDontSee('invitee@example.com')
            ->assertDontSee('<form', false);

        $this->assertSecureHeaders($response);
        $this->assertSame(1, Invitation::count());
    }

    public function test_registration_authority_is_token_bound_and_ignores_request_supplied_identity_fields(): void
    {
        [$invitationA, $issuedA] = $this->createInvitation('SENT', email: 'a@example.com');
        [$invitationB] = $this->createInvitation('SENT', email: 'b@example.com');

        $gender = GenderOption::where('code', 'MALE')->firstOrFail();
        $designer = Designer::create([
            'name' => 'Active Designer',
            'normalized_name' => 'active-designer',
            'slug' => 'active-designer',
            'source_url' => 'https://www.huntstreet.com/designer',
            'source_synced_at' => '2026-12-20T22:36:15+07:00',
            'is_active' => true,
        ]);

        $response = $this->post(route('invitation.store', ['token' => $issuedA->rawToken]), [
            'full_name' => 'Invitee A',
            'birth_date' => '1990-01-01',
            'gender_option_id' => $gender->id,
            'designers' => [$designer->id],
            'email' => 'attacker@example.com',
            'invitation_id' => $invitationB->id,
            'status_id' => $invitationB->status_id,
            'registration_code' => 'HBZ-26-HACKED',
        ]);

        $response->assertRedirect(route('invitation.show', ['token' => $issuedA->rawToken]));

        $registration = Registration::sole();
        $this->assertSame($invitationA->id, $registration->invitation_id);
        $this->assertNotSame('HBZ-26-HACKED', $registration->registration_code);
        $this->assertSame('a@example.com', Notification::sole()->recipient_email_snapshot);

        $this->assertSame('REGISTERED', $invitationA->fresh()->status->code);
        $this->assertSame('SENT', $invitationB->fresh()->status->code);
        $this->assertNull($invitationB->fresh()->registration);

        $this->assertDatabaseMissing('notifications', ['recipient_email_snapshot' => 'attacker@example.com']);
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
    private function createInvitation(string $statusCode, ?string $tokenExpiresAt = null, string $email = 'invitee@example.com'): array
    {
        $status = InvitationStatus::where('code', $statusCode)->firstOrFail();

        $invitation = Invitation::create([
            'email' => $email,
            'email_normalized' => mb_strtolower($email),
            'status_id' => $status->id,
            'invited_by_user_id' => $this->admin->id,
        ]);

        $issued = app(InvitationTokenService::class)->issue(
            $invitation,
            CarbonImmutable::parse($tokenExpiresAt ?? '2026-12-20T10:00:00+07:00'),
        );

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
