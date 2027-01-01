<?php

namespace App\Jobs;

use App\Mail\ThankYouEmail;
use App\Models\Notification;
use App\Models\NotificationStatus;
use App\Models\Registration;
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
 * Sends the delayed thank-you email for one registration. The notification row
 * is the single source of truth for recipient/status (SEC-CHECK-16/17).
 */
class SendThankYouEmail implements ShouldBeEncrypted, ShouldQueue, ShouldQueueAfterCommit
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 4;

    public int $timeout = 60;

    public function __construct(
        public readonly int $notificationId,
    ) {}

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [60, 300, 900];
    }

    public function handle(): void
    {
        $notification = DB::transaction(function (): ?Notification {
            $notification = Notification::query()
                ->lockForUpdate()
                ->find($this->notificationId);

            if ($notification === null) {
                return null;
            }

            $status = (string) NotificationStatus::query()->whereKey($notification->status_id)->value('code');

            if ($status === 'SENT') {
                return null;
            }

            $processingStatus = NotificationStatus::query()->where('code', 'PROCESSING')->first();
            if ($processingStatus === null) {
                throw new RuntimeException('Notification status PROCESSING is not seeded.');
            }

            $notification->status_id = $processingStatus->getKey();
            $notification->attempt_count = (int) $notification->attempt_count + 1;
            $notification->save();

            return $notification;
        });

        if ($notification === null) {
            return;
        }

        $registration = Registration::query()
            ->with('genderOption')
            ->find($notification->registration_id);

        if ($registration === null) {
            $this->markFailed($notification, 'REGISTRATION_MISSING');

            return;
        }

        try {
            $sent = Mail::to($notification->recipient_email_snapshot)
                ->send(new ThankYouEmail(
                    $registration->full_name,
                    $registration->registration_code,
                ));

            $providerMessageId = $sent?->getMessageId();

            DB::transaction(function () use ($notification, $providerMessageId): void {
                $row = Notification::query()->lockForUpdate()->find($notification->getKey());

                if ($row === null) {
                    return;
                }

                $sentStatus = NotificationStatus::query()->where('code', 'SENT')->firstOrFail();

                $row->status_id = $sentStatus->getKey();
                $row->provider_message_id = in_array($providerMessageId, [null, ''], true) ? null : $providerMessageId;
                $row->sent_at = now();
                $row->last_error_code = null;
                $row->save();
            });
        } catch (Throwable $e) {
            $errorCode = $e instanceof TransportExceptionInterface ? 'MAIL_TRANSPORT_ERROR' : 'MAIL_SEND_ERROR';

            DB::transaction(function () use ($notification, $errorCode): void {
                $row = Notification::query()->lockForUpdate()->find($notification->getKey());

                if ($row === null) {
                    return;
                }

                $status = (string) NotificationStatus::query()->whereKey($row->status_id)->value('code');

                if ($status === 'SENT') {
                    return;
                }

                $retryingStatus = NotificationStatus::query()->where('code', 'RETRYING')->firstOrFail();

                $row->status_id = $retryingStatus->getKey();
                $row->last_error_code = $errorCode;
                $row->save();
            });

            throw new RuntimeException('Thank-you delivery failed: '.$errorCode);
        }
    }

    public function failed(Throwable $e): void
    {
        $context = DB::transaction(function () use ($e): ?array {
            $notification = Notification::query()
                ->lockForUpdate()
                ->find($this->notificationId);

            if ($notification === null) {
                return null;
            }

            $status = (string) NotificationStatus::query()->whereKey($notification->status_id)->value('code');

            if ($status === 'SENT') {
                return null;
            }

            $failedStatus = NotificationStatus::query()->where('code', 'FAILED')->firstOrFail();

            $notification->status_id = $failedStatus->getKey();
            $notification->last_error_code ??= $e instanceof TimeoutExceededException
                ? 'DELIVERY_TIMEOUT'
                : 'DELIVERY_FAILED';
            $notification->save();

            return [
                'job' => self::class,
                'notification_id' => $notification->getKey(),
                'registration_id' => $notification->registration_id,
                'error_code' => $notification->last_error_code,
            ];
        });

        if ($context !== null) {
            Log::error('Thank-you delivery job failed', $context);
        }
    }

    private function markFailed(Notification $notification, string $errorCode): void
    {
        DB::transaction(function () use ($notification, $errorCode): void {
            $row = Notification::query()->lockForUpdate()->find($notification->getKey());

            if ($row === null) {
                return;
            }

            $failedStatus = NotificationStatus::query()->where('code', 'FAILED')->firstOrFail();

            $row->status_id = $failedStatus->getKey();
            $row->last_error_code = $errorCode;
            $row->save();
        });
    }
}
