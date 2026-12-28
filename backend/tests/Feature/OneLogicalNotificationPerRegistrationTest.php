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
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Database\Seeders\GenderOptionSeeder;
use Database\Seeders\InvitationStatusSeeder;
use Database\Seeders\NotificationStatusSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserStatusSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OneLogicalNotificationPerRegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_successful_registration_creates_exactly_one_logical_notification(): void
    {
        [$invitation, $token, $gender, $designer] = $this->fixtures();

        $registration = app(RegisterInvitee::class)->handle($invitation, [
            'full_name' => 'One Notification',
            'birth_date' => '1990-01-01',
            'gender_option_id' => $gender->id,
            'designers' => [$designer->id],
        ]);

        $this->assertSame(1, Notification::count());
        $notification = Notification::sole();
        $this->assertSame($registration->id, $notification->registration_id);
        $this->assertSame(
            sprintf('huntbazaar:registration:%d:thank-you', $registration->id),
            $notification->deduplication_key,
        );
        $this->assertSame('SCHEDULED', $notification->status->code);
    }

    public function test_repeated_registration_attempt_does_not_create_second_notification(): void
    {
        [$invitation, $token, $gender, $designer] = $this->fixtures();

        app(RegisterInvitee::class)->handle($invitation, [
            'full_name' => 'First',
            'birth_date' => '1990-01-01',
            'gender_option_id' => $gender->id,
            'designers' => [$designer->id],
        ]);

        $this->assertSame(1, Notification::count());

        // Simulate a concurrent/duplicate attempt: the invitation is already
        // registered, so RegisterInvitee must throw and leave the single
        // logical notification untouched.
        $this->expectException(AlreadyRegisteredException::class);
        app(RegisterInvitee::class)->handle($invitation, [
            'full_name' => 'Second',
            'birth_date' => '1991-02-02',
            'gender_option_id' => $gender->id,
            'designers' => [$designer->id],
        ]);

        $this->assertSame(1, Notification::count());
    }

    public function test_failed_validation_path_creates_no_notification(): void
    {
        [$invitation, $token, $gender, $designer] = $this->fixtures();

        // Past deadline → rejected before any registration/notification.
        config(['huntbazaar.deadline.override_at' => '2026-12-10T10:00:00+07:00']);

        $this->expectException(RegistrationDeadlinePassedException::class);
        app(RegisterInvitee::class)->handle($invitation, [
            'full_name' => 'Late',
            'birth_date' => '1990-01-01',
            'gender_option_id' => $gender->id,
            'designers' => [$designer->id],
        ]);

        $this->assertSame(0, Notification::count());
        $this->assertSame(0, Registration::count());
    }

    /**
     * @return array{0: Invitation, 1: InvitationToken, 2: GenderOption, 3: Designer}
     */
    private function fixtures(): array
    {
        $this->seed([
            RoleSeeder::class,
            UserStatusSeeder::class,
            InvitationStatusSeeder::class,
            GenderOptionSeeder::class,
            NotificationStatusSeeder::class,
        ]);

        $role = Role::where('code', 'ADMIN')->firstOrFail();
        $userStatus = UserStatus::where('code', 'ACTIVE')->firstOrFail();
        $inviter = User::create([
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'email_normalized' => 'admin@example.com',
            'password' => 'password123',
            'role_id' => $role->id,
            'status_id' => $userStatus->id,
        ]);

        $invitation = Invitation::create([
            'email' => 'invitee@example.com',
            'email_normalized' => 'invitee@example.com',
            'status_id' => InvitationStatus::where('code', 'SENT')->firstOrFail()->id,
            'invited_by_user_id' => $inviter->id,
            'first_sent_at' => now(),
            'last_sent_at' => now(),
        ]);

        $tokenService = app(InvitationTokenService::class);
        $issued = $tokenService->issue($invitation, CarbonImmutable::parse('2026-12-20T10:00:00+07:00'));
        $token = $issued->token;

        $gender = GenderOption::where('code', 'MALE')->firstOrFail();
        $designer = Designer::create([
            'name' => 'Active Designer',
            'normalized_name' => 'active-designer',
            'slug' => 'active-designer',
            'source_url' => 'https://www.huntstreet.com/designer',
            'source_synced_at' => '2026-12-20T22:36:15+07:00',
            'is_active' => true,
        ]);

        config([
            'huntbazaar.deadline.override_at' => '2026-12-20T10:00:00+07:00',
            'huntbazaar.deadline.timezone' => 'Asia/Jakarta',
            'huntbazaar.notification.thank_you_delay_seconds' => 3600,
            'queue.default' => 'database',
        ]);

        Carbon::setTestNow(Carbon::parse('2026-12-16T10:00:00+07:00'));

        return [$invitation, $token, $gender, $designer];
    }
}
