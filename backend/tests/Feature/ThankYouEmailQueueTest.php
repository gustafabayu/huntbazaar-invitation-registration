<?php

namespace Tests\Feature;

use App\Actions\Registrations\RegisterInvitee;
use App\Jobs\SendThankYouEmail;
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
use Carbon\CarbonImmutable;
use Database\Seeders\GenderOptionSeeder;
use Database\Seeders\InvitationStatusSeeder;
use Database\Seeders\NotificationStatusSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserStatusSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;
use Tests\TestCase;

class ThankYouEmailQueueTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'queue.default' => 'database',
            'mail.default' => 'array',
            'huntbazaar.deadline.override_at' => '2026-12-20T10:00:00+07:00',
            'huntbazaar.deadline.timezone' => 'Asia/Jakarta',
            'huntbazaar.notification.thank_you_delay_seconds' => 3600,
            'huntbazaar.event.name' => 'HUNTBAZAAR',
            'huntbazaar.event.date' => '2026-12-12',
        ]);

        $this->seed([
            RoleSeeder::class,
            UserStatusSeeder::class,
            InvitationStatusSeeder::class,
            GenderOptionSeeder::class,
            NotificationStatusSeeder::class,
        ]);

        Carbon::setTestNow(Carbon::parse('2026-12-16T10:00:00+07:00'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_registration_dispatches_delayed_job_after_commit(): void
    {
        $fixtures = $this->register();

        $notification = Notification::sole();

        $this->assertDatabaseCount('jobs', 1);

        $jobRecord = DB::table('jobs')->first();
        $payload = json_decode($jobRecord->payload, true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(SendThankYouEmail::class, $payload['data']['commandName']);
        $this->assertSame(4, $payload['maxTries']);
        $this->assertSame(60, $payload['timeout']);
        $this->assertSame('60,300,900', $payload['backoff']);

        // Delay is measured from dispatch time (now), not from registered_at.
        $this->assertEqualsWithDelta(3600, Carbon::now()->diffInSeconds($notification->scheduled_at, false), 1);
        $this->assertStringNotContainsString($fixtures['email'], $jobRecord->payload);
        $this->assertStringNotContainsString($fixtures['fullName'], $jobRecord->payload);
    }

    public function test_job_waits_until_scheduled_time_before_sending(): void
    {
        $this->register();

        // One hour minus one second: the job must not run yet.
        Carbon::setTestNow(Carbon::parse('2026-12-16T10:59:59+07:00'));
        $this->workOnce();

        $this->assertDatabaseCount('jobs', 1);
        $this->assertSame('SCHEDULED', Notification::sole()->status->code);
        $this->assertCount(0, $this->arrayTransport()->messages());

        // At the scheduled time the job runs and sends.
        Carbon::setTestNow(Carbon::parse('2026-12-16T11:00:00+07:00'));
        $this->workOnce();

        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);

        $notification = Notification::sole();
        $this->assertSame('SENT', $notification->status->code);
        $this->assertSame(1, $notification->attempt_count);
        $this->assertNotNull($notification->sent_at);
        $this->assertNull($notification->last_error_code);
        $this->assertSame('invitee@example.com', $notification->recipient_email_snapshot);

        $sent = $this->arrayTransport()->messages()[0];
        $body = $sent->toString();
        $this->assertStringContainsString('invitee@example.com', $sent->getEnvelope()->getRecipients()[0]->getEncodedAddress() ?? $body);

        $this->assertStringContainsString('Thank you for registering for HUNTBAZAAR', $body);
        $this->assertStringContainsString('HUNTBAZAAR', $body);
        $this->assertStringContainsString('2026-12-12', $body);
        $this->assertStringContainsString('HBZ-26-', $body);
        $this->assertStringNotContainsString('birth_date', $body);
    }

    public function test_rolled_back_registration_does_not_queue_a_job(): void
    {
        $invitation = $this->createInvitation();
        $token = $this->issueToken($invitation);
        $gender = GenderOption::where('code', 'MALE')->firstOrFail();
        $designer = $this->createDesigner();

        config(['huntbazaar.notification.thank_you_delay_seconds' => 0]);

        try {
            DB::transaction(function () use ($invitation, $gender, $designer): void {
                app(RegisterInvitee::class)->handle($invitation, [
                    'full_name' => 'Rolled Back',
                    'birth_date' => '1990-01-01',
                    'gender_option_id' => $gender->id,
                    'designers' => [$designer->id],
                ]);

                // The job must not be visible inside the outer transaction.
                $this->assertDatabaseCount('jobs', 0);

                throw new RuntimeException('rollback');
            });
        } catch (RuntimeException $e) {
            $this->assertSame('rollback', $e->getMessage());
        }

        $this->assertDatabaseCount('registrations', 0);
        $this->assertDatabaseCount('notifications', 0);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_transport_failure_moves_notification_to_retrying_with_safe_error_code(): void
    {
        $this->register();

        $notification = Notification::sole();

        // Make the job immediately available, then force a transport failure.
        DB::table('jobs')->update(['available_at' => now()->timestamp]);

        Mail::mailer()->setSymfonyTransport(new FailingThankYouTransport);

        $this->workOnce();

        $notification->refresh();

        // The job threw and was released back onto the queue for backoff.
        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseCount('failed_jobs', 0);
        $this->assertSame(1, (int) DB::table('jobs')->first()->attempts);
        $this->assertSame('RETRYING', $notification->status->code);
        $this->assertSame(1, $notification->attempt_count);
        $this->assertSame('MAIL_TRANSPORT_ERROR', $notification->last_error_code);
        $this->assertNull($notification->sent_at);
        $this->assertNull($notification->provider_message_id);

        $failedPayload = (string) DB::table('jobs')->first()->payload;
        $this->assertStringNotContainsString('invitee@example.com', $failedPayload);
        $this->assertStringNotContainsString('Invitee Name', $failedPayload);
    }

    public function test_duplicate_execution_after_sent_is_a_no_op(): void
    {
        $this->register();

        DB::table('jobs')->update(['available_at' => now()->timestamp]);

        $this->workOnce();
        $this->workOnce();

        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);

        $notification = Notification::sole();
        $this->assertSame('SENT', $notification->status->code);
        $this->assertSame(1, $notification->attempt_count);
        $this->assertCount(1, $this->arrayTransport()->messages());
    }

    public function test_worker_retries_with_bounded_backoff_then_marks_failed_without_cancelling_registration(): void
    {
        $this->register();

        Log::spy();

        $notification = Notification::sole();
        $arrayTransport = $this->arrayTransport();
        $canary = 'smtp-secret-canary invitee@example.com Invitee Name';

        DB::table('jobs')->update(['available_at' => now()->timestamp]);
        Mail::mailer()->setSymfonyTransport(new FailingThankYouTransport);

        foreach ([60, 300, 900] as $index => $backoff) {
            $this->workOnce();

            $jobRecord = DB::table('jobs')->first();
            $this->assertNotNull($jobRecord);
            $this->assertSame($index + 1, (int) $jobRecord->attempts);
            $this->assertLessThanOrEqual(
                2,
                abs((int) $jobRecord->available_at - now()->timestamp - $backoff),
            );

            $notification->refresh();
            $this->assertSame('RETRYING', $notification->status->code);
            $this->assertSame($index + 1, $notification->attempt_count);
            $this->assertSame('MAIL_TRANSPORT_ERROR', $notification->last_error_code);
            $this->assertNull($notification->sent_at);
            $this->assertNull($notification->provider_message_id);
            $this->assertDatabaseCount('failed_jobs', 0);

            // Email failure must never cancel the registration.
            $this->assertSame(1, Registration::count());
            $this->assertSame('REGISTERED', Invitation::sole()->status->code);
            $this->assertNotNull(Invitation::sole()->registered_at);

            DB::table('jobs')->update(['available_at' => now()->timestamp]);
        }

        $this->workOnce();

        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 1);
        $this->assertCount(0, $arrayTransport->messages());

        $notification->refresh();
        $this->assertSame('FAILED', $notification->status->code);
        $this->assertSame(4, $notification->attempt_count);
        $this->assertSame('MAIL_TRANSPORT_ERROR', $notification->last_error_code);
        $this->assertNull($notification->sent_at);
        $this->assertNull($notification->provider_message_id);
        $this->assertStringNotContainsString($canary, (string) $notification->last_error_code);
        $this->assertSame(1, Notification::count());

        // Registration is intact: delivery failure is isolated and observable,
        // but does not cancel or alter the registration. REQ-MAIL-004.
        $this->assertSame(1, Registration::count());
        $this->assertSame('REGISTERED', Invitation::sole()->status->code);
        $this->assertNotNull(Invitation::sole()->registered_at);

        $failedJob = DB::table('failed_jobs')->first();
        $this->assertStringContainsString('Thank-you delivery failed: MAIL_TRANSPORT_ERROR', $failedJob->exception);
        $this->assertStringNotContainsString($canary, $failedJob->exception);
        $this->assertStringNotContainsString('invitee@example.com', $failedJob->exception);
        $this->assertStringNotContainsString('Invitee Name', $failedJob->exception);
        $this->assertStringNotContainsString('invitee@example.com', $failedJob->payload);
        $this->assertStringNotContainsString('Invitee Name', $failedJob->payload);

        Log::shouldHaveReceived('error')
            ->atLeast()->once()
            ->withArgs(function (string $message, array $context) use ($canary, $notification): bool {
                $encoded = json_encode($context, JSON_THROW_ON_ERROR);

                return $message === 'Thank-you delivery job failed'
                    && $context['job'] === SendThankYouEmail::class
                    && $context['notification_id'] === $notification->getKey()
                    && $context['registration_id'] === $notification->registration_id
                    && $context['error_code'] === 'MAIL_TRANSPORT_ERROR'
                    && ! str_contains($encoded, $canary)
                    && ! str_contains($encoded, 'invitee@example.com')
                    && ! str_contains($encoded, 'Invitee Name');
            });
    }

    public function test_recipient_always_comes_from_invitation_record_not_request_input(): void
    {
        $invitation = $this->createInvitation();
        $this->issueToken($invitation);
        $gender = GenderOption::where('code', 'MALE')->firstOrFail();
        $designer = $this->createDesigner();

        app(RegisterInvitee::class)->handle($invitation, [
            'full_name' => 'Invitee Name',
            'birth_date' => '1990-01-01',
            'gender_option_id' => $gender->id,
            'designers' => [$designer->id],
            // An extra request field must never become the recipient.
            'email' => 'attacker@example.com',
        ]);

        $notification = Notification::sole();

        // Recipient is the stored invitation email, never the request input.
        $this->assertSame('invitee@example.com', $notification->recipient_email_snapshot);

        $payload = (string) DB::table('jobs')->first()->payload;
        $this->assertStringNotContainsString('attacker@example.com', $payload);
    }

    public function test_worker_outage_job_is_processed_after_recovery_after_due_time(): void
    {
        $registeredAt = Carbon::parse('2026-12-16T10:00:00+07:00');

        $this->register();

        $notification = Notification::sole();
        $this->assertSame(
            $registeredAt->getTimestamp() + 3600,
            $notification->scheduled_at->getTimestamp(),
        );

        // Worker is down: jump well past the due time without processing anything.
        Carbon::setTestNow(Carbon::parse('2026-12-16T12:30:00+07:00'));

        // The schedule is fixed; the job is still queued, not lost or failed.
        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseCount('failed_jobs', 0);
        $this->assertSame('SCHEDULED', Notification::sole()->status->code);
        $this->assertCount(0, $this->arrayTransport()->messages());

        // Worker recovers and processes the overdue job.
        $recovery = Carbon::now();
        $this->workOnce();

        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);

        $notification->refresh();
        $this->assertSame('SENT', $notification->status->code);
        $this->assertSame($recovery->getTimestamp(), $notification->sent_at->getTimestamp());

        // Actual delivery (worker recovery) is later than the scheduled due time:
        // the queue guarantees the due time, not exact 3600s inbox arrival.
        $this->assertGreaterThan(
            $notification->scheduled_at->getTimestamp(),
            $notification->sent_at->getTimestamp(),
        );
        $this->assertCount(1, $this->arrayTransport()->messages());
    }

    public function test_unique_deduplication_key_blocks_second_logical_notification(): void
    {
        $this->register();
        $notification = Notification::sole();

        $this->expectException(UniqueConstraintViolationException::class);

        DB::table('notifications')->insert([
            'registration_id' => $notification->registration_id,
            'status_id' => $notification->status_id,
            'channel' => 'EMAIL',
            'template_key' => 'thank-you',
            'recipient_email_snapshot' => $notification->recipient_email_snapshot,
            'deduplication_key' => $notification->deduplication_key,
            'scheduled_at' => $notification->scheduled_at,
            'attempt_count' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_retry_does_not_create_new_logical_notification_and_success_records_provider_message_id(): void
    {
        $this->register();

        $notification = Notification::sole();
        DB::table('jobs')->update(['available_at' => now()->timestamp]);

        $inner = $this->arrayTransport();
        Mail::mailer()->setSymfonyTransport(new FlakyThankYouTransport($inner));

        // First attempt fails → retryable, still exactly one logical notification.
        $this->workOnce();

        $notification->refresh();
        $this->assertSame('RETRYING', $notification->status->code);
        $this->assertSame(1, $notification->attempt_count);
        $this->assertSame(1, Notification::count());
        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseCount('failed_jobs', 0);
        $this->assertCount(0, $inner->messages());

        // Second attempt succeeds (provider recovers).
        DB::table('jobs')->update(['available_at' => now()->timestamp]);
        $this->workOnce();

        $notification->refresh();
        $this->assertSame('SENT', $notification->status->code);
        $this->assertSame(2, $notification->attempt_count);
        $this->assertSame(1, Notification::count());
        $this->assertNotNull($notification->provider_message_id);
        $this->assertNull($notification->last_error_code);
        $this->assertNotNull($notification->sent_at);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
        $this->assertCount(1, $inner->messages());
    }

    private function register(): array
    {
        $invitation = $this->createInvitation();
        $this->issueToken($invitation);
        $gender = GenderOption::where('code', 'MALE')->firstOrFail();
        $designer = $this->createDesigner();

        app(RegisterInvitee::class)->handle($invitation, [
            'full_name' => 'Invitee Name',
            'birth_date' => '1990-01-01',
            'gender_option_id' => $gender->id,
            'designers' => [$designer->id],
        ]);

        return ['email' => 'invitee@example.com', 'fullName' => 'Invitee Name'];
    }

    private function createInvitation(): Invitation
    {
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

        return Invitation::create([
            'email' => 'invitee@example.com',
            'email_normalized' => 'invitee@example.com',
            'status_id' => InvitationStatus::where('code', 'SENT')->firstOrFail()->id,
            'invited_by_user_id' => $inviter->id,
            'first_sent_at' => now(),
            'last_sent_at' => now(),
        ]);
    }

    private function issueToken(Invitation $invitation): void
    {
        app(InvitationTokenService::class)
            ->issue($invitation, CarbonImmutable::parse('2026-12-20T10:00:00+07:00'));
    }

    private function createDesigner(): Designer
    {
        return Designer::create([
            'name' => 'Active Designer',
            'normalized_name' => 'active-designer',
            'slug' => 'active-designer',
            'source_url' => 'https://www.huntstreet.com/designer',
            'source_synced_at' => '2026-12-20T22:36:15+07:00',
            'is_active' => true,
        ]);
    }

    private function workOnce(): void
    {
        Artisan::call('queue:work', [
            'connection' => 'database',
            '--once' => true,
            '--queue' => 'default',
            '--sleep' => 0,
        ]);
    }

    private function arrayTransport(): ArrayTransport
    {
        $transport = Mail::mailer()->getSymfonyTransport();
        $this->assertInstanceOf(ArrayTransport::class, $transport);

        return $transport;
    }
}

class FailingThankYouTransport implements TransportInterface
{
    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        throw new TransportException('provider down');
    }

    public function __toString(): string
    {
        return 'failing';
    }
}

class FlakyThankYouTransport implements TransportInterface
{
    private bool $failed = false;

    public function __construct(private readonly ArrayTransport $inner) {}

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        if (! $this->failed) {
            $this->failed = true;

            throw new TransportException('transient provider outage');
        }

        return $this->inner->send($message, $envelope);
    }

    public function __toString(): string
    {
        return 'flaky';
    }
}
