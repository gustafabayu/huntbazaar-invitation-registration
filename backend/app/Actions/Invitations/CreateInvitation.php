<?php

namespace App\Actions\Invitations;

use App\Exceptions\DuplicateInvitationException;
use App\Jobs\SendInvitationEmail;
use App\Models\EmailDeliveryStatus;
use App\Models\Invitation;
use App\Models\InvitationEmailDelivery;
use App\Models\InvitationStatus;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\InvitationTokenService;
use App\Support\IssuedInvitationToken;
use App\Support\RegistrationDeadline;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class CreateInvitation
{
    public function __construct(
        private readonly InvitationTokenService $tokens,
        private readonly AuditLogger $audit,
    ) {}

    public function handle(string $email, User $inviter): IssuedInvitationToken
    {
        $email = trim($email);
        $normalized = mb_strtolower($email);

        $status = InvitationStatus::query()->where('code', 'PENDING_SEND')->first();
        if ($status === null) {
            throw new RuntimeException('Invitation status lookup is not seeded.');
        }

        $queuedStatus = EmailDeliveryStatus::query()->where('code', 'QUEUED')->first();
        if ($queuedStatus === null) {
            throw new RuntimeException('Email delivery status lookup is not seeded.');
        }

        try {
            return DB::transaction(function () use ($email, $normalized, $inviter, $status, $queuedStatus) {
                if (Invitation::query()->where('email_normalized', $normalized)->exists()) {
                    throw new DuplicateInvitationException($normalized);
                }

                $invitation = Invitation::create([
                    'email' => $email,
                    'email_normalized' => $normalized,
                    'status_id' => $status->id,
                    'invited_by_user_id' => $inviter->id,
                ]);

                $issued = $this->tokens->issue($invitation, RegistrationDeadline::resolve());

                $delivery = InvitationEmailDelivery::create([
                    'invitation_id' => $invitation->getKey(),
                    'status_id' => $queuedStatus->id,
                    'recipient_email_snapshot' => $invitation->email,
                    'message_type' => 'INVITATION',
                    'deduplication_key' => sprintf(
                        'huntbazaar:invitation:%d:token:%d',
                        $invitation->getKey(),
                        $issued->token->getKey(),
                    ),
                    'attempt_count' => 0,
                    'scheduled_at' => now(),
                ]);

                SendInvitationEmail::dispatch($delivery->getKey(), $issued->rawToken);

                $this->audit->record(
                    $inviter,
                    'invitation.create',
                    'invitation',
                    $invitation->getKey(),
                    'SUCCESS',
                    metadata: ['delivery_id' => $delivery->getKey()],
                );

                return $issued;
            });
        } catch (UniqueConstraintViolationException) {
            throw new DuplicateInvitationException($normalized);
        }
    }
}
