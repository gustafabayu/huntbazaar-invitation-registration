<?php

namespace Tests\Feature;

use App\Actions\Registrations\RegisterInvitee;
use App\Exceptions\AlreadyRegisteredException;
use App\Exceptions\RegistrationDeadlinePassedException;
use App\Models\Designer;
use App\Models\GenderOption;
use App\Models\Invitation;
use App\Models\InvitationStatus;
use App\Models\InvitationToken;
use App\Models\Notification;
use App\Models\Registration;
use App\Models\Role;
use App\Models\User;
use App\Models\UserStatus;
use App\Services\InvitationTokenService;
use Carbon\CarbonImmutable;
use Database\Seeders\GenderOptionSeeder;
use Database\Seeders\InvitationStatusSeeder;
use Database\Seeders\NotificationStatusSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserStatusSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class RegisterInviteeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-16T10:00:00+07:00'));

        config([
            'huntbazaar.deadline.override_at' => '2026-12-20T10:00:00+07:00',
            'huntbazaar.deadline.timezone' => 'Asia/Jakarta',
            'huntbazaar.notification.thank_you_delay_seconds' => 3600,
            'queue.default' => 'database',
        ]);

        $this->seed([
            RoleSeeder::class,
            UserStatusSeeder::class,
            InvitationStatusSeeder::class,
            GenderOptionSeeder::class,
            NotificationStatusSeeder::class,
        ]);

        $role = Role::where('code', 'ADMIN')->firstOrFail();
        $userStatus = UserStatus::where('code', 'ACTIVE')->firstOrFail();
        $this->inviter = User::create([
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'email_normalized' => 'admin@example.com',
            'password' => 'password123',
            'role_id' => $role->id,
            'status_id' => $userStatus->id,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_invitee_can_register_atomically(): void
    {
        $invitation = $this->createInvitation('SENT');
        $token = $this->issueToken($invitation, '2026-12-20T10:00:00+07:00');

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

        $this->assertInstanceOf(Registration::class, $registration);
        $this->assertSame('Trần Anh Đức', $registration->full_name);
        $this->assertSame('1995-05-21', $registration->birth_date->format('Y-m-d'));
        $this->assertSame($gender->id, $registration->gender_option_id);
        $this->assertMatchesRegularExpression('/^HBZ-26-[A-Z0-9]{6}$/', $registration->registration_code);

        // Invitation transitioned to REGISTERED.
        $this->assertSame('REGISTERED', $invitation->fresh()->status->code);
        $this->assertNotNull($invitation->fresh()->registered_at);

        // Token marked write-used.
        $this->assertNotNull($token->fresh()->used_at);

        // Designer pivot attached.
        $this->assertTrue(
            $registration->fresh()->designers->contains($designer)
        );
        $this->assertSame(1, $registration->designers()->count());

        // One logical notification outbox record (SCHEDULED).
        $this->assertSame(1, Notification::count());
        $notification = Notification::sole();
        $this->assertSame($registration->id, $notification->registration_id);
        $this->assertSame('SCHEDULED', $notification->status->code);
        $this->assertSame('thank-you', $notification->template_key);
        $this->assertSame('invitee@example.com', $notification->recipient_email_snapshot);
        $this->assertSame(
            sprintf('huntbazaar:registration:%d:thank-you', $registration->id),
            $notification->deduplication_key,
        );
    }

    public function test_registration_code_is_unique_across_invitations(): void
    {
        $first = $this->createInvitation('SENT', 'first@example.com');
        $this->issueToken($first, '2026-12-20T10:00:00+07:00');
        $second = $this->createInvitation('SENT', 'second@example.com');
        $this->issueToken($second, '2026-12-20T10:00:00+07:00');

        $gender = GenderOption::where('code', 'MALE')->firstOrFail();
        $designer = Designer::create([
            'name' => 'Designer',
            'normalized_name' => 'designer',
            'slug' => 'designer',
            'source_url' => 'https://www.huntstreet.com/designer',
            'source_synced_at' => '2026-12-20T22:36:15+07:00',
            'is_active' => true,
        ]);

        $firstCode = app(RegisterInvitee::class)->handle($first, [
            'full_name' => 'First',
            'birth_date' => '1990-01-01',
            'gender_option_id' => $gender->id,
            'designers' => [$designer->id],
        ])->registration_code;

        $secondCode = app(RegisterInvitee::class)->handle($second, [
            'full_name' => 'Second',
            'birth_date' => '1991-02-02',
            'gender_option_id' => $gender->id,
            'designers' => [$designer->id],
        ])->registration_code;

        $this->assertNotSame($firstCode, $secondCode);
        $this->assertSame(2, Registration::count());
    }

    public function test_already_registered_invitation_is_rejected_without_partial_state(): void
    {
        $invitation = $this->createInvitation('SENT');
        $this->issueToken($invitation, '2026-12-20T10:00:00+07:00');

        $gender = GenderOption::where('code', 'MALE')->firstOrFail();
        $designer = Designer::create([
            'name' => 'Designer',
            'normalized_name' => 'designer',
            'slug' => 'designer',
            'source_url' => 'https://www.huntstreet.com/designer',
            'source_synced_at' => '2026-12-20T22:36:15+07:00',
            'is_active' => true,
        ]);

        app(RegisterInvitee::class)->handle($invitation, [
            'full_name' => 'First',
            'birth_date' => '1990-01-01',
            'gender_option_id' => $gender->id,
            'designers' => [$designer->id],
        ]);

        $this->expectException(AlreadyRegisteredException::class);
        app(RegisterInvitee::class)->handle($invitation, [
            'full_name' => 'Second',
            'birth_date' => '1991-02-02',
            'gender_option_id' => $gender->id,
            'designers' => [$designer->id],
        ]);

        $this->assertSame(1, Registration::count());
        $this->assertSame(1, Notification::count());
    }

    public function test_single_use_guaranteed_when_registration_already_exists(): void
    {
        // Simulate a concurrent request that already won: a Registration row
        // exists for the invitation before this request runs. REG-008.
        $invitation = $this->createInvitation('SENT');
        $this->issueToken($invitation, '2026-12-20T10:00:00+07:00');

        $gender = GenderOption::where('code', 'MALE')->firstOrFail();
        $designer = Designer::create([
            'name' => 'Designer',
            'normalized_name' => 'designer',
            'slug' => 'designer',
            'source_url' => 'https://www.huntstreet.com/designer',
            'source_synced_at' => '2026-12-20T22:36:15+07:00',
            'is_active' => true,
        ]);

        Registration::create([
            'invitation_id' => $invitation->id,
            'registration_code' => 'HBZ-26-EXISTING',
            'full_name' => 'Someone Else',
            'birth_date' => '1980-01-01',
            'gender_option_id' => $gender->id,
            'registered_at' => now(),
        ]);

        $this->expectException(AlreadyRegisteredException::class);
        app(RegisterInvitee::class)->handle($invitation, [
            'full_name' => 'Latecomer',
            'birth_date' => '1991-02-02',
            'gender_option_id' => $gender->id,
            'designers' => [$designer->id],
        ]);

        $this->assertSame(1, Registration::count());
        $this->assertSame(1, Notification::count());
    }

    public function test_past_deadline_is_rejected_without_partial_state(): void
    {
        config(['huntbazaar.deadline.override_at' => '2026-12-10T10:00:00+07:00']);

        $invitation = $this->createInvitation('SENT');
        $this->issueToken($invitation, '2026-12-20T10:00:00+07:00');

        $gender = GenderOption::where('code', 'MALE')->firstOrFail();
        $designer = Designer::create([
            'name' => 'Designer',
            'normalized_name' => 'designer',
            'slug' => 'designer',
            'source_url' => 'https://www.huntstreet.com/designer',
            'source_synced_at' => '2026-12-20T22:36:15+07:00',
            'is_active' => true,
        ]);

        $this->expectException(RegistrationDeadlinePassedException::class);
        app(RegisterInvitee::class)->handle($invitation, [
            'full_name' => 'First',
            'birth_date' => '1990-01-01',
            'gender_option_id' => $gender->id,
            'designers' => [$designer->id],
        ]);

        $this->assertSame(0, Registration::count());
        $this->assertSame(0, Notification::count());
        $this->assertNull($invitation->fresh()->registered_at);
    }

    public function test_inactive_gender_option_is_rejected(): void
    {
        $invitation = $this->createInvitation('SENT');
        $this->issueToken($invitation, '2026-12-20T10:00:00+07:00');

        $inactive = GenderOption::create([
            'code' => 'INACTIVE',
            'label' => 'Inactive',
            'is_active' => false,
            'display_order' => 9,
        ]);
        $designer = Designer::create([
            'name' => 'Designer',
            'normalized_name' => 'designer',
            'slug' => 'designer',
            'source_url' => 'https://www.huntstreet.com/designer',
            'source_synced_at' => '2026-12-20T22:36:15+07:00',
            'is_active' => true,
        ]);

        $this->expectException(\RuntimeException::class);
        app(RegisterInvitee::class)->handle($invitation, [
            'full_name' => 'First',
            'birth_date' => '1990-01-01',
            'gender_option_id' => $inactive->id,
            'designers' => [$designer->id],
        ]);

        $this->assertSame(0, Registration::count());
    }

    public function test_inactive_designer_is_rejected(): void
    {
        $invitation = $this->createInvitation('SENT');
        $this->issueToken($invitation, '2026-12-20T10:00:00+07:00');

        $gender = GenderOption::where('code', 'MALE')->firstOrFail();
        $inactive = Designer::create([
            'name' => 'Inactive Designer',
            'normalized_name' => 'inactive-designer',
            'slug' => 'inactive-designer',
            'source_url' => 'https://www.huntstreet.com/designer',
            'source_synced_at' => '2026-12-20T22:36:15+07:00',
            'is_active' => false,
        ]);

        $this->expectException(\RuntimeException::class);
        app(RegisterInvitee::class)->handle($invitation, [
            'full_name' => 'First',
            'birth_date' => '1990-01-01',
            'gender_option_id' => $gender->id,
            'designers' => [$inactive->id],
        ]);

        $this->assertSame(0, Registration::count());
    }

    public function test_unknown_designer_is_rejected(): void
    {
        $invitation = $this->createInvitation('SENT');
        $this->issueToken($invitation, '2026-12-20T10:00:00+07:00');

        $gender = GenderOption::where('code', 'MALE')->firstOrFail();

        $this->expectException(\RuntimeException::class);
        app(RegisterInvitee::class)->handle($invitation, [
            'full_name' => 'First',
            'birth_date' => '1990-01-01',
            'gender_option_id' => $gender->id,
            'designers' => [999999],
        ]);

        $this->assertSame(0, Registration::count());
    }

    public function test_used_token_is_rejected(): void
    {
        $invitation = $this->createInvitation('SENT');
        $token = $this->issueToken($invitation, '2026-12-20T10:00:00+07:00');
        $token->fill(['used_at' => now()])->save();

        $gender = GenderOption::where('code', 'MALE')->firstOrFail();
        $designer = Designer::create([
            'name' => 'Designer',
            'normalized_name' => 'designer',
            'slug' => 'designer',
            'source_url' => 'https://www.huntstreet.com/designer',
            'source_synced_at' => '2026-12-20T22:36:15+07:00',
            'is_active' => true,
        ]);

        $this->expectException(\RuntimeException::class);
        app(RegisterInvitee::class)->handle($invitation, [
            'full_name' => 'First',
            'birth_date' => '1990-01-01',
            'gender_option_id' => $gender->id,
            'designers' => [$designer->id],
        ]);

        $this->assertSame(0, Registration::count());
    }

    public function test_duplicate_designer_ids_are_deduplicated(): void
    {
        $invitation = $this->createInvitation('SENT');
        $this->issueToken($invitation, '2026-12-20T10:00:00+07:00');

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
            'full_name' => 'Duplicate Designer',
            'birth_date' => '1990-01-01',
            'gender_option_id' => $gender->id,
            'designers' => [$designer->id, $designer->id],
        ]);

        $this->assertSame(1, $registration->designers()->count());
    }

    private function createInvitation(string $statusCode, string $email = 'invitee@example.com'): Invitation
    {
        $status = InvitationStatus::where('code', $statusCode)->firstOrFail();

        return Invitation::create([
            'email' => $email,
            'email_normalized' => mb_strtolower($email),
            'status_id' => $status->id,
            'invited_by_user_id' => $this->inviter->id,
        ]);
    }

    private function issueToken(Invitation $invitation, string $expiresAt): InvitationToken
    {
        return app(InvitationTokenService::class)->issue(
            $invitation,
            CarbonImmutable::parse($expiresAt)
        )->token;
    }
}
