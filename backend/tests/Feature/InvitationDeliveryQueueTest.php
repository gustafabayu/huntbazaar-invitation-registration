<?php

namespace Tests\Feature;

use App\Actions\Invitations\CreateInvitation;
use App\Jobs\SendInvitationEmail;
use App\Models\Invitation;
use App\Models\InvitationEmailDelivery;
use App\Models\Role;
use App\Models\User;
use App\Models\UserStatus;
use Database\Seeders\EmailDeliveryStatusSeeder;
use Database\Seeders\InvitationStatusSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserStatusSeeder;
use Illuminate\Mail\Transport\ArrayTransport;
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

class InvitationDeliveryQueueTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('migrate:fresh')->assertExitCode(0);

        config([
            'queue.default' => 'database',
            'mail.default' => 'array',
            'huntbazaar.deadline.override_at' => now()->addMonth()->toIso8601String(),
            'huntbazaar.deadline.technical_test_received_at' => '2026-11-15T10:31:27+07:00',
            'huntbazaar.deadline.timezone' => 'Asia/Jakarta',
            'huntbazaar.invitation.path' => 'invitation',
            'huntbazaar.event.name' => 'HUNTBAZAAR',
            'huntbazaar.event.date' => '2026-12-12',
        ]);

        $this->seed([
            InvitationStatusSeeder::class,
            EmailDeliveryStatusSeeder::class,
            RoleSeeder::class,
            UserStatusSeeder::class,
        ]);
    }

    public function test_create_invitation_queues_encrypted_job_after_commit_and_worker_sends(): void
    {
        $issued = app(CreateInvitation::class)->handle('Invitee@Example.com', $this->createAdmin());
        $rawToken = $issued->rawToken;

        $delivery = InvitationEmailDelivery::sole();
        $this->assertSame('QUEUED', $delivery->status->code);
        $this->assertSame('Invitee@Example.com', $delivery->recipient_email_snapshot);
        $this->assertSame('INVITATION', $delivery->message_type);
        $this->assertSame(
            sprintf('huntbazaar:invitation:%d:token:%d', $delivery->invitation_id, $issued->token->id),
            $delivery->deduplication_key,
        );
        $this->assertSame(0, $delivery->attempt_count);
        $this->assertNotNull($delivery->scheduled_at);

        $this->assertDatabaseCount('jobs', 1);
        $jobRecord = DB::table('jobs')->first();
        $this->assertSame(0, (int) $jobRecord->attempts);
        $this->assertStringNotContainsString($rawToken, $jobRecord->payload);
        $this->assertStringNotContainsString('Invitee@Example.com', $jobRecord->payload);
        $this->assertStringNotContainsString('rawToken', $jobRecord->payload);

        $payload = json_decode($jobRecord->payload, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(SendInvitationEmail::class, $payload['data']['commandName']);
        $this->assertSame(4, $payload['maxTries']);
        $this->assertSame(60, $payload['timeout']);
        $this->assertSame('60,300,900', $payload['backoff']);
        $this->assertNotSame('', $payload['data']['command']);

        $this->workOnce();

        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
        $this->assertCount(1, $this->arrayTransport()->messages());

        $delivery->refresh();
        $this->assertSame('SENT', $delivery->status->code);
        $this->assertSame(1, $delivery->attempt_count);
        $this->assertNotNull($delivery->sent_at);
        $this->assertNotNull($delivery->provider_message_id);
        $this->assertNull($delivery->last_error_code);
        $this->assertStringNotContainsString($rawToken, json_encode($delivery->getAttributes(), JSON_THROW_ON_ERROR));
        $this->assertSame('SENT', Invitation::sole()->status->code);
    }

    public function test_job_is_queued_only_after_outer_transaction_commits(): void
    {
        $admin = $this->createAdmin();

        $issued = DB::transaction(function () use ($admin) {
            $issued = app(CreateInvitation::class)->handle('after-commit@example.com', $admin);
            $this->assertDatabaseCount('invitations', 1);
            $this->assertDatabaseCount('invitation_email_deliveries', 1);
            $this->assertDatabaseCount('jobs', 0);

            return $issued;
        });

        $this->assertNotNull($issued->token);
        $this->assertDatabaseCount('jobs', 1);
    }

    public function test_rolled_back_creation_does_not_queue_a_job(): void
    {
        $admin = $this->createAdmin();
        $create = app(CreateInvitation::class);

        try {
            DB::transaction(function () use ($create, $admin): void {
                $create->handle('rollback@example.com', $admin);

                throw new RuntimeException('rollback');
            });
            $this->fail('Expected rollback exception.');
        } catch (RuntimeException $e) {
            $this->assertSame('rollback', $e->getMessage());
        }

        $this->assertDatabaseCount('invitations', 0);
        $this->assertDatabaseCount('invitation_tokens', 0);
        $this->assertDatabaseCount('invitation_email_deliveries', 0);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_worker_retries_with_bounded_backoff_then_marks_failed_without_changing_invitation(): void
    {
        $issued = app(CreateInvitation::class)->handle('Invitee@Example.com', $this->createAdmin());
        $delivery = InvitationEmailDelivery::sole();
        $arrayTransport = $this->arrayTransport();
        $canary = 'smtp-secret-canary '.$issued->rawToken.' Invitee@Example.com';
        Mail::mailer()->setSymfonyTransport(new FailingQueueInvitationTransport($canary));
        Log::spy();

        foreach ([60, 300, 900] as $index => $backoff) {
            $this->workOnce();

            $jobRecord = DB::table('jobs')->first();
            $this->assertNotNull($jobRecord);
            $this->assertSame($index + 1, (int) $jobRecord->attempts);
            $this->assertLessThanOrEqual(
                2,
                abs((int) $jobRecord->available_at - now()->timestamp - $backoff),
            );

            $delivery->refresh();
            $this->assertSame('RETRYING', $delivery->status->code);
            $this->assertSame($index + 1, $delivery->attempt_count);
            $this->assertSame('MAIL_TRANSPORT_ERROR', $delivery->last_error_code);
            $this->assertNull($delivery->sent_at);
            $this->assertNull($delivery->provider_message_id);
            $this->assertSame('PENDING_SEND', Invitation::sole()->status->code);
            $this->assertDatabaseCount('failed_jobs', 0);

            DB::table('jobs')->update(['available_at' => now()->timestamp]);
        }

        $this->workOnce();

        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 1);
        $this->assertCount(0, $arrayTransport->messages());

        $delivery->refresh();
        $this->assertSame('FAILED', $delivery->status->code);
        $this->assertSame(4, $delivery->attempt_count);
        $this->assertSame('MAIL_TRANSPORT_ERROR', $delivery->last_error_code);
        $this->assertNull($delivery->sent_at);
        $this->assertNull($delivery->provider_message_id);
        $this->assertStringNotContainsString($canary, (string) $delivery->last_error_code);
        $this->assertStringNotContainsString($issued->rawToken, json_encode($delivery->getAttributes(), JSON_THROW_ON_ERROR));
        $this->assertSame(1, InvitationEmailDelivery::count());

        $invitation = Invitation::sole();
        $this->assertSame('PENDING_SEND', $invitation->status->code);
        $this->assertNull($invitation->first_sent_at);
        $this->assertNull($invitation->last_sent_at);
        $this->assertNull($invitation->registered_at);

        $failedJob = DB::table('failed_jobs')->first();
        $this->assertStringContainsString('Invitation delivery failed: MAIL_TRANSPORT_ERROR', $failedJob->exception);
        $this->assertStringNotContainsString($canary, $failedJob->exception);
        $this->assertStringNotContainsString($issued->rawToken, $failedJob->exception);
        $this->assertStringNotContainsString('Invitee@Example.com', $failedJob->exception);
        $this->assertStringNotContainsString($issued->rawToken, $failedJob->payload);
        $this->assertStringNotContainsString('Invitee@Example.com', $failedJob->payload);

        Log::shouldHaveReceived('error')
            ->atLeast()->once()
            ->withArgs(function (string $message, array $context) use ($canary, $delivery, $invitation, $issued): bool {
                $encoded = json_encode($context, JSON_THROW_ON_ERROR);

                return $message === 'Invitation delivery job failed'
                    && $context['job'] === SendInvitationEmail::class
                    && $context['delivery_id'] === $delivery->getKey()
                    && $context['invitation_id'] === $invitation->getKey()
                    && $context['error_code'] === 'MAIL_TRANSPORT_ERROR'
                    && ! str_contains($encoded, $canary)
                    && ! str_contains($encoded, $issued->rawToken)
                    && ! str_contains($encoded, 'Invitee@Example.com');
            });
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

class FailingQueueInvitationTransport implements TransportInterface
{
    public function __construct(private readonly string $message) {}

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        throw new TransportException($this->message);
    }

    public function __toString(): string
    {
        return 'failing';
    }
}
