<?php

namespace App\Jobs;

use App\Exceptions\InvalidInvitationTransitionException;
use App\Mail\InvitationEmail;
use App\Models\EmailDeliveryStatus;
use App\Models\Invitation;
use App\Models\InvitationEmailDelivery;
use App\Models\InvitationStatus;
use App\Models\InvitationToken;
use App\Services\AuditLogger;
use App\Services\InvitationStatusService;
use App\Services\InvitationTokenService;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Throwable;

/**
 * Sends one logical invitation email. The raw token travels only inside the
 * encrypted queue payload; delivery state and recipient come from the
 * persisted delivery row (SEC-CHECK-16/17).
 */
class SendInvitationEmail implements ShouldBeEncrypted, ShouldQueue, ShouldQueueAfterCommit
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 4;

    public int $timeout = 60;

    public function __construct(
        public readonly int $deliveryId,
        private readonly string $rawToken,
    ) {}

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [60, 300, 900];
    }

    public function handle(InvitationStatusService $statuses, AuditLogger $audit): void
    {
        $delivery = DB::transaction(function () use ($audit): ?InvitationEmailDelivery {
            $delivery = InvitationEmailDelivery::query()
                ->lockForUpdate()
                ->find($this->deliveryId);

            if ($delivery === null || $this->statusCode($delivery) === 'SENT') {
                return null;
            }

            $now = now();
            $invitation = Invitation::query()->find($delivery->invitation_id);
            $token = InvitationToken::query()
                ->where('invitation_id', $delivery->invitation_id)
                ->where('token_hash', InvitationTokenService::hash($this->rawToken))
                ->first();

            if ($invitation === null || $token === null || ! $this->tokenIsSendable($token, $invitation, $now)) {
                $delivery->status_id = $this->statusId('FAILED');
                $delivery->last_attempt_at = $now;
                $delivery->last_error_code = 'INVITATION_UNAVAILABLE';
                $delivery->save();

                $audit->record(
                    null,
                    'invitation.delivery',
                    'invitation',
                    $delivery->invitation_id,
                    'FAILURE',
                    reason: 'INVITATION_UNAVAILABLE',
                    metadata: ['delivery_id' => $delivery->getKey()],
                );

                return null;
            }

            $delivery->status_id = $this->statusId('SENDING');
            $delivery->attempt_count++;
            $delivery->last_attempt_at = $now;
            $delivery->last_error_code = null;
            $delivery->save();

            return $delivery;
        });

        if ($delivery === null) {
            return;
        }

        try {
            $sent = Mail::to($delivery->recipient_email_snapshot)
                ->send(new InvitationEmail($this->rawToken));

            $providerMessageId = $sent?->getMessageId();

            DB::transaction(function () use ($providerMessageId, $audit): void {
                $delivery = InvitationEmailDelivery::query()
                    ->lockForUpdate()
                    ->find($this->deliveryId);

                if ($delivery === null) {
                    return;
                }

                $delivery->status_id = $this->statusId('SENT');
                $delivery->provider_message_id = in_array($providerMessageId, [null, ''], true) ? null : $providerMessageId;
                $delivery->sent_at = now();
                $delivery->last_error_code = null;
                $delivery->save();

                $audit->record(
                    null,
                    'invitation.delivery',
                    'invitation',
                    $delivery->invitation_id,
                    'SUCCESS',
                    metadata: ['delivery_id' => $delivery->getKey()],
                );
            });
        } catch (Throwable $e) {
            $errorCode = $this->safeErrorCode($e);

            DB::transaction(function () use ($errorCode): void {
                $delivery = InvitationEmailDelivery::query()
                    ->lockForUpdate()
                    ->find($this->deliveryId);

                if ($delivery === null || $this->statusCode($delivery) === 'SENT') {
                    return;
                }

                $delivery->status_id = $this->statusId('RETRYING');
                $delivery->last_error_code = $errorCode;
                $delivery->save();
            });

            throw new RuntimeException('Invitation delivery failed: '.$errorCode);
        }

        $invitation = Invitation::query()->find($delivery->invitation_id);

        if ($invitation !== null) {
            try {
                $statuses->markSent($invitation);
            } catch (InvalidInvitationTransitionException) {
                // Provider accepted the email; keep the delivery recorded if
                // another transition changed the invitation concurrently.
            }
        }
    }

    public function failed(Throwable $e): void
    {
        $context = DB::transaction(function () use ($e): ?array {
            $delivery = InvitationEmailDelivery::query()
                ->lockForUpdate()
                ->find($this->deliveryId);

            if ($delivery === null || $this->statusCode($delivery) === 'SENT') {
                return null;
            }

            $delivery->status_id = $this->statusId('FAILED');
            $delivery->last_error_code ??= $e instanceof TimeoutExceededException
                ? 'DELIVERY_TIMEOUT'
                : 'DELIVERY_FAILED';
            $delivery->save();

            app(AuditLogger::class)->record(
                null,
                'invitation.delivery',
                'invitation',
                $delivery->invitation_id,
                'FAILURE',
                reason: $delivery->last_error_code,
                metadata: ['delivery_id' => $delivery->getKey()],
            );

            return [
                'job' => self::class,
                'delivery_id' => $delivery->getKey(),
                'invitation_id' => $delivery->invitation_id,
                'error_code' => $delivery->last_error_code,
            ];
        });

        if ($context !== null) {
            Log::error('Invitation delivery job failed', $context);
        }
    }

    private function tokenIsSendable(InvitationToken $token, Invitation $invitation, CarbonInterface $now): bool
    {
        if ($token->used_at !== null || $token->revoked_at !== null || $token->expires_at->lte($now)) {
            return false;
        }

        $statusCode = InvitationStatus::query()->whereKey($invitation->status_id)->value('code');

        return $statusCode === 'PENDING_SEND';
    }

    private function safeErrorCode(Throwable $e): string
    {
        return $e instanceof TransportExceptionInterface ? 'MAIL_TRANSPORT_ERROR' : 'MAIL_SEND_ERROR';
    }

    private function statusCode(InvitationEmailDelivery $delivery): string
    {
        return (string) EmailDeliveryStatus::query()->whereKey($delivery->status_id)->value('code');
    }

    private function statusId(string $code): int
    {
        $id = EmailDeliveryStatus::query()->where('code', $code)->value('id');

        if ($id === null) {
            throw new RuntimeException("Email delivery status {$code} is not seeded.");
        }

        return (int) $id;
    }
}
