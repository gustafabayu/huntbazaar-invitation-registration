<?php

namespace Tests\Feature;

use App\Models\EmailDeliveryStatus;
use App\Models\GenderOption;
use App\Models\Invitation;
use App\Models\InvitationEmailDelivery;
use App\Models\InvitationStatus;
use App\Models\Notification;
use App\Models\NotificationStatus;
use App\Models\Registration;
use App\Models\Role;
use App\Models\User;
use App\Models\UserStatus;
use Database\Seeders\EmailDeliveryStatusSeeder;
use Database\Seeders\GenderOptionSeeder;
use Database\Seeders\InvitationStatusSeeder;
use Database\Seeders\NotificationStatusSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserStatusSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class QueueStatusCommandTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2027-01-01T10:00:00+07:00'));

        $this->seed([
            InvitationStatusSeeder::class,
            EmailDeliveryStatusSeeder::class,
            NotificationStatusSeeder::class,
            RoleSeeder::class,
            UserStatusSeeder::class,
            GenderOptionSeeder::class,
        ]);

        $this->admin = User::create([
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'email_normalized' => 'admin@example.com',
            'password' => 'password123',
            'role_id' => Role::where('code', 'ADMIN')->value('id'),
            'status_id' => UserStatus::where('code', 'ACTIVE')->value('id'),
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_empty_queue_reports_zero_metrics_and_passes(): void
    {
        $this->artisan('huntbazaar:queue-status')
            ->expectsOutput('Pending jobs: 0')
            ->expectsOutput('Delayed jobs: 0')
            ->expectsOutput('Reserved jobs: 0')
            ->expectsOutput('Retrying jobs (attempts > 0): 0')
            ->expectsOutput('Oldest pending job age (seconds): none')
            ->expectsOutput('Failed jobs: 0')
            ->expectsOutput('Invitation deliveries: QUEUED=0, SENDING=0, SENT=0, RETRYING=0, FAILED=0')
            ->expectsOutput('Thank-you notifications: SCHEDULED=0, PROCESSING=0, SENT=0, RETRYING=0, FAILED=0')
            ->expectsOutput('Queue health check passed.')
            ->assertExitCode(0);
    }

    public function test_reports_backlog_age_retries_and_failed_jobs_with_failing_exit_code(): void
    {
        $now = now()->timestamp;

        foreach ([
            ['queue' => 'default', 'attempts' => 1, 'reserved_at' => null, 'available_at' => $now - 120, 'created_at' => $now - 120],
            ['queue' => 'default', 'attempts' => 0, 'reserved_at' => null, 'available_at' => $now - 10, 'created_at' => $now - 10],
            ['queue' => 'default', 'attempts' => 2, 'reserved_at' => null, 'available_at' => $now + 300, 'created_at' => $now],
            ['queue' => 'default', 'attempts' => 0, 'reserved_at' => $now, 'available_at' => $now - 5, 'created_at' => $now - 5],
            ['queue' => 'other', 'attempts' => 0, 'reserved_at' => null, 'available_at' => $now - 500, 'created_at' => $now - 500],
        ] as $job) {
            DB::table('jobs')->insert($job + ['payload' => '{}']);
        }

        DB::table('failed_jobs')->insert([
            'uuid' => (string) Str::uuid(),
            'connection' => 'database',
            'queue' => 'default',
            'payload' => '{}',
            'exception' => 'RuntimeException: test failure',
            'failed_at' => now(),
        ]);

        $this->artisan('huntbazaar:queue-status')
            ->expectsOutput('Pending jobs: 2')
            ->expectsOutput('Delayed jobs: 1')
            ->expectsOutput('Reserved jobs: 1')
            ->expectsOutput('Retrying jobs (attempts > 0): 2')
            ->expectsOutput('Oldest pending job age (seconds): 120')
            ->expectsOutput('Failed jobs: 1')
            ->expectsOutput('Invitation deliveries: QUEUED=0, SENDING=0, SENT=0, RETRYING=0, FAILED=0')
            ->expectsOutput('Thank-you notifications: SCHEDULED=0, PROCESSING=0, SENT=0, RETRYING=0, FAILED=0')
            ->expectsOutput('Queue health check failed: failed jobs or failed mail deliveries need operator attention.')
            ->assertExitCode(1);
    }

    public function test_reports_delivery_and_notification_outcomes_and_fails_on_logical_failures(): void
    {
        $invitation = $this->makeInvitation('SENT');

        foreach (['QUEUED', 'SENT', 'RETRYING', 'FAILED', 'FAILED'] as $index => $statusCode) {
            InvitationEmailDelivery::create([
                'invitation_id' => $invitation->id,
                'status_id' => EmailDeliveryStatus::where('code', $statusCode)->value('id'),
                'recipient_email_snapshot' => $invitation->email,
                'message_type' => 'INVITATION',
                'deduplication_key' => 'delivery-'.$index,
            ]);
        }

        $gender = GenderOption::where('code', 'MALE')->firstOrFail();
        $registration = Registration::create([
            'invitation_id' => $invitation->id,
            'registration_code' => 'HBZ-27-ABC123',
            'full_name' => 'Invitee Name',
            'birth_date' => '1995-05-21',
            'gender_option_id' => $gender->id,
            'registered_at' => now(),
        ]);

        foreach (['SCHEDULED', 'SENT', 'FAILED'] as $index => $statusCode) {
            Notification::create([
                'registration_id' => $registration->id,
                'status_id' => NotificationStatus::where('code', $statusCode)->value('id'),
                'recipient_email_snapshot' => $invitation->email,
                'deduplication_key' => 'notification-'.$index,
                'scheduled_at' => now()->addHour(),
            ]);
        }

        $this->artisan('huntbazaar:queue-status')
            ->expectsOutput('Pending jobs: 0')
            ->expectsOutput('Failed jobs: 0')
            ->expectsOutput('Invitation deliveries: QUEUED=1, SENDING=0, SENT=1, RETRYING=1, FAILED=2')
            ->expectsOutput('Thank-you notifications: SCHEDULED=1, PROCESSING=0, SENT=1, RETRYING=0, FAILED=1')
            ->expectsOutput('Queue health check failed: failed jobs or failed mail deliveries need operator attention.')
            ->assertExitCode(1);
    }

    private function makeInvitation(string $statusCode): Invitation
    {
        return Invitation::create([
            'email' => 'invitee@example.com',
            'email_normalized' => 'invitee@example.com',
            'status_id' => InvitationStatus::where('code', $statusCode)->value('id'),
            'invited_by_user_id' => $this->admin->id,
        ]);
    }
}
