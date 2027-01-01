<?php

namespace Tests\Feature;

use App\Actions\Invitations\CreateInvitation;
use App\Jobs\SendInvitationEmail;
use App\Models\Invitation;
use App\Models\InvitationEmailDelivery;
use App\Models\Role;
use App\Models\User;
use App\Models\UserStatus;
use App\Services\AuditLogger;
use App\Services\InvitationStatusService;
use App\Services\InvitationTokenService;
use App\Support\InvitationLink;
use App\Support\IssuedInvitationToken;
use Database\Seeders\EmailDeliveryStatusSeeder;
use Database\Seeders\InvitationStatusSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserStatusSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use Tests\TestCase;

class InvitationDeliveryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();

        config([
            'huntbazaar.deadline.override_at' => now()->addMonth()->toIso8601String(),
            'huntbazaar.deadline.technical_test_received_at' => '2026-11-15T10:31:27+07:00',
            'huntbazaar.deadline.timezone' => 'Asia/Jakarta',
            'huntbazaar.invitation.path' => 'invitation',
            'huntbazaar.event.name' => 'HUNTBAZAAR',
            'huntbazaar.event.date' => '2026-12-12',
            'mail.default' => 'array',
        ]);

        $this->seed([
            InvitationStatusSeeder::class,
            EmailDeliveryStatusSeeder::class,
            RoleSeeder::class,
            UserStatusSeeder::class,
        ]);
    }

    public function test_job_sends_invitation_to_stored_recipient_and_records_acceptance(): void
    {
        [$issued, $delivery] = $this->createInvitation();

        $this->runJob($issued, $delivery);

        $delivery->refresh();
        $this->assertSame('SENT', $delivery->status->code);
        $this->assertSame(1, $delivery->attempt_count);
        $this->assertNotNull($delivery->last_attempt_at);
        $this->assertNotNull($delivery->sent_at);
        $this->assertNull($delivery->last_error_code);
        $this->assertNotNull($delivery->provider_message_id);
        $this->assertSame('Invitee@Example.com', $delivery->recipient_email_snapshot);
        $this->assertStringNotContainsString($issued->rawToken, json_encode($delivery->getAttributes(), JSON_THROW_ON_ERROR));

        $invitation = Invitation::sole();
        $this->assertSame('SENT', $invitation->status->code);
        $this->assertNotNull($invitation->first_sent_at);
        $this->assertNotNull($invitation->last_sent_at);

        $messages = $this->arrayTransport()->messages();
        $this->assertCount(1, $messages);
        $this->assertSame($delivery->provider_message_id, $messages->first()->getMessageId());

        $email = $messages->first()->getOriginalMessage();
        $this->assertInstanceOf(Email::class, $email);
        $this->assertSame('Your invitation to HUNTBAZAAR', $email->getSubject());
        $this->assertStringNotContainsString('invitee@example.com', (string) $email->getSubject());
        $this->assertStringNotContainsString($issued->rawToken, (string) $email->getSubject());

        $to = $email->getTo();
        $this->assertCount(1, $to);
        $this->assertSame('Invitee@Example.com', $to[0]->getAddress());
        $this->assertSame([], $email->getCc());
        $this->assertSame([], $email->getBcc());

        $body = (string) $email->getTextBody();
        $this->assertStringContainsString(InvitationLink::for($issued->rawToken), $body);
        $this->assertStringContainsString('HUNTBAZAAR', $body);
        $this->assertStringContainsString('2026-12-12', $body);
    }

    public function test_invitation_email_reflects_configured_event_name_and_date(): void
    {
        [$issued, $delivery] = $this->createInvitation();
        config([
            'huntbazaar.event.name' => 'HUNTBAZAAR 2027',
            'huntbazaar.event.date' => '2027-01-05',
        ]);

        $this->runJob($issued, $delivery);

        $email = $this->arrayTransport()->messages()->first()->getOriginalMessage();
        $this->assertInstanceOf(Email::class, $email);
        $this->assertSame('Your invitation to HUNTBAZAAR 2027', $email->getSubject());

        $body = (string) $email->getTextBody();
        $this->assertStringContainsString('HUNTBAZAAR 2027', $body);
        $this->assertStringContainsString('Event date: 2027-01-05', $body);
        $this->assertStringNotContainsString('2026-12-12', $body);
    }

    public function test_repeated_job_execution_does_not_send_duplicate(): void
    {
        [$issued, $delivery] = $this->createInvitation();

        $this->runJob($issued, $delivery);
        $delivery->refresh();
        $providerMessageId = $delivery->provider_message_id;

        $this->runJob($issued, $delivery);

        $this->assertCount(1, $this->arrayTransport()->messages());
        $this->assertSame(1, InvitationEmailDelivery::count());
        $delivery->refresh();
        $this->assertSame('SENT', $delivery->status->code);
        $this->assertSame(1, $delivery->attempt_count);
        $this->assertSame($providerMessageId, $delivery->provider_message_id);
    }

    public function test_failed_attempt_records_safe_error_and_retry_succeeds(): void
    {
        [$issued, $delivery] = $this->createInvitation();
        $arrayTransport = $this->arrayTransport();
        $canary = 'smtp-secret-canary '.$issued->rawToken.' invitee@example.com';
        Mail::mailer()->setSymfonyTransport(new FailingInvitationTransport($canary));

        $job = $this->job($issued, $delivery);
        try {
            $job->handle(app(InvitationStatusService::class), app(AuditLogger::class));
            $this->fail('Expected delivery exception.');
        } catch (RuntimeException $e) {
            $this->assertSame('Invitation delivery failed: MAIL_TRANSPORT_ERROR', $e->getMessage());
            $this->assertStringNotContainsString($canary, $e->getMessage());
            $this->assertStringNotContainsString($issued->rawToken, $e->getMessage());
            $this->assertStringNotContainsString('invitee@example.com', $e->getMessage());
        }

        $delivery->refresh();
        $this->assertSame('RETRYING', $delivery->status->code);
        $this->assertSame(1, $delivery->attempt_count);
        $this->assertSame('MAIL_TRANSPORT_ERROR', $delivery->last_error_code);
        $this->assertNull($delivery->sent_at);
        $this->assertNull($delivery->provider_message_id);
        $this->assertStringNotContainsString($issued->rawToken, json_encode($delivery->getAttributes(), JSON_THROW_ON_ERROR));

        $invitation = Invitation::sole();
        $this->assertSame('PENDING_SEND', $invitation->status->code);
        $this->assertNull($invitation->first_sent_at);
        $this->assertCount(0, $arrayTransport->messages());

        Mail::mailer()->setSymfonyTransport($arrayTransport);
        $this->runJob($issued, $delivery);

        $delivery->refresh();
        $this->assertSame('SENT', $delivery->status->code);
        $this->assertSame(2, $delivery->attempt_count);
        $this->assertNull($delivery->last_error_code);
        $this->assertNotNull($delivery->sent_at);
        $this->assertNotNull($delivery->provider_message_id);
        $this->assertSame(1, InvitationEmailDelivery::count());
        $this->assertSame('SENT', $invitation->fresh()->status->code);
        $this->assertCount(1, $arrayTransport->messages());
    }

    public function test_final_failure_marks_failed_without_changing_invitation(): void
    {
        [$issued, $delivery] = $this->createInvitation();
        $this->arrayTransport();
        Mail::mailer()->setSymfonyTransport(new FailingInvitationTransport('provider failure'));

        $job = $this->job($issued, $delivery);
        try {
            $job->handle(app(InvitationStatusService::class), app(AuditLogger::class));
            $this->fail('Expected delivery exception.');
        } catch (RuntimeException) {
            // Expected; the worker invokes failed() after the final attempt.
        }

        $job->failed(new RuntimeException('Invitation delivery failed: MAIL_TRANSPORT_ERROR'));

        $delivery->refresh();
        $this->assertSame('FAILED', $delivery->status->code);
        $this->assertSame('MAIL_TRANSPORT_ERROR', $delivery->last_error_code);
        $this->assertSame(1, $delivery->attempt_count);
        $this->assertNull($delivery->sent_at);
        $this->assertSame('PENDING_SEND', Invitation::sole()->status->code);
        $this->assertSame(1, InvitationEmailDelivery::count());
    }

    public function test_timeout_failure_uses_safe_timeout_code(): void
    {
        [$issued, $delivery] = $this->createInvitation();

        $this->job($issued, $delivery)->failed(new TimeoutExceededException('timed out with '.$issued->rawToken));

        $delivery->refresh();
        $this->assertSame('FAILED', $delivery->status->code);
        $this->assertSame('DELIVERY_TIMEOUT', $delivery->last_error_code);
        $this->assertStringNotContainsString($issued->rawToken, (string) $delivery->last_error_code);
    }

    public function test_job_does_not_send_when_token_is_revoked(): void
    {
        [$issued, $delivery] = $this->createInvitation();
        app(InvitationTokenService::class)->revoke($issued->token->fresh());

        $this->runJob($issued, $delivery);

        $this->assertCount(0, $this->arrayTransport()->messages());
        $delivery->refresh();
        $this->assertSame('FAILED', $delivery->status->code);
        $this->assertSame('INVITATION_UNAVAILABLE', $delivery->last_error_code);
        $this->assertSame(0, $delivery->attempt_count);
        $this->assertNotNull($delivery->last_attempt_at);
        $this->assertSame('PENDING_SEND', Invitation::sole()->status->code);
    }

    public function test_job_rejects_token_that_does_not_match_persisted_hash(): void
    {
        [, $delivery] = $this->createInvitation();

        $job = new SendInvitationEmail($delivery->getKey(), str_repeat('A', 43));
        $job->handle(app(InvitationStatusService::class), app(AuditLogger::class));

        $this->assertCount(0, $this->arrayTransport()->messages());
        $delivery->refresh();
        $this->assertSame('FAILED', $delivery->status->code);
        $this->assertSame('INVITATION_UNAVAILABLE', $delivery->last_error_code);
        $this->assertSame('PENDING_SEND', Invitation::sole()->status->code);
    }

    /**
     * @return array{0: IssuedInvitationToken, 1: InvitationEmailDelivery}
     */
    private function createInvitation(): array
    {
        $admin = $this->createAdmin();
        $issued = app(CreateInvitation::class)->handle('Invitee@Example.com', $admin);

        return [$issued, InvitationEmailDelivery::sole()];
    }

    private function job(IssuedInvitationToken $issued, InvitationEmailDelivery $delivery): SendInvitationEmail
    {
        return new SendInvitationEmail($delivery->getKey(), $issued->rawToken);
    }

    private function runJob(IssuedInvitationToken $issued, InvitationEmailDelivery $delivery): void
    {
        $this->job($issued, $delivery)->handle(app(InvitationStatusService::class), app(AuditLogger::class));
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

class FailingInvitationTransport implements TransportInterface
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
