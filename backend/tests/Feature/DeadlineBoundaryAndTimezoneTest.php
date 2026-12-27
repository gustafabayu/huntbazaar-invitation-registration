<?php

namespace Tests\Feature;

use App\Models\Invitation;
use App\Models\InvitationStatus;
use App\Models\Role;
use App\Models\User;
use App\Models\UserStatus;
use App\Services\InvitationTokenService;
use App\Support\InvitationResolution;
use App\Support\RegistrationDeadline;
use Carbon\CarbonImmutable;
use Database\Seeders\InvitationStatusSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserStatusSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class DeadlineBoundaryAndTimezoneTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-15T10:31:27+07:00'));

        config([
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
        ]);

        $role = Role::where('code', 'ADMIN')->firstOrFail();
        $status = UserStatus::where('code', 'ACTIVE')->firstOrFail();

        $this->admin = User::create([
            'name' => 'Admin User',
            'email' => 'admin@example.com',
            'email_normalized' => 'admin@example.com',
            'password' => 'password123',
            'role_id' => $role->id,
            'status_id' => $status->id,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_calendar_month_deadline_calculation_across_month_ends(): void
    {
        // Receipt on January 31 should resolve to February 28 (or 29 in leap year) via addMonthNoOverflow
        config([
            'huntbazaar.deadline.override_at' => null,
            'huntbazaar.deadline.technical_test_received_at' => '2026-01-31T23:59:59+07:00',
            'huntbazaar.deadline.timezone' => 'Asia/Jakarta',
        ]);

        $deadline = RegistrationDeadline::resolve();
        $this->assertSame('2026-02-28T23:59:59+07:00', $deadline->toIso8601String());
    }

    public function test_deadline_boundary_exact_instant_rejection(): void
    {
        // Deadline set to 2026-12-15T10:31:27+07:00
        config([
            'huntbazaar.deadline.override_at' => '2026-12-15T10:31:27+07:00',
        ]);

        [$invitation, $issued] = $this->createInvitation('SENT');

        // Exactly at deadline instant
        Carbon::setTestNow(Carbon::parse('2026-12-15T10:31:27+07:00'));

        $response = $this->get(route('invitation.show', ['token' => $issued->rawToken]));
        $response->assertStatus(410)->assertSee('Registration closed');
    }

    public function test_deadline_boundary_one_second_before_is_open(): void
    {
        config([
            'huntbazaar.deadline.override_at' => '2026-12-15T10:31:27+07:00',
        ]);

        [$invitation, $issued] = $this->createInvitation('SENT');

        // One second before deadline instant
        Carbon::setTestNow(Carbon::parse('2026-12-15T10:31:26+07:00'));

        $response = $this->get(route('invitation.show', ['token' => $issued->rawToken]));
        $response->assertOk()->assertSee('Invitation registration');
    }

    public function test_deadline_boundary_one_second_after_is_closed(): void
    {
        config([
            'huntbazaar.deadline.override_at' => '2026-12-15T10:31:27+07:00',
        ]);

        [$invitation, $issued] = $this->createInvitation('SENT');

        // One second after deadline instant
        Carbon::setTestNow(Carbon::parse('2026-12-15T10:31:28+07:00'));

        $response = $this->get(route('invitation.show', ['token' => $issued->rawToken]));
        $response->assertStatus(410)->assertSee('Registration closed');
    }

    public function test_different_timezone_deadline_handling(): void
    {
        config([
            'huntbazaar.deadline.timezone' => 'America/New_York',
            'huntbazaar.deadline.override_at' => '2026-12-15T10:31:27-05:00',
        ]);

        $deadline = RegistrationDeadline::resolve();
        $this->assertSame('America/New_York', $deadline->timezoneName);
        $this->assertSame('2026-12-15T10:31:27-05:00', $deadline->toIso8601String());
    }

    private function createInvitation(string $statusCode): array
    {
        $status = InvitationStatus::where('code', $statusCode)->firstOrFail();

        $invitation = Invitation::create([
            'email' => 'invitee@example.com',
            'email_normalized' => 'invitee@example.com',
            'status_id' => $status->id,
            'invited_by_user_id' => $this->admin->id,
        ]);

        $issued = app(InvitationTokenService::class)->issue(
            $invitation,
            CarbonImmutable::parse('2027-01-01T00:00:00+07:00'),
        );

        return [$invitation->fresh(), $issued];
    }
}
