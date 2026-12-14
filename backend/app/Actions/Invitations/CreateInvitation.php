<?php

namespace App\Actions\Invitations;

use App\Exceptions\DuplicateInvitationException;
use App\Models\Invitation;
use App\Models\InvitationStatus;
use App\Models\User;
use App\Services\InvitationTokenService;
use App\Support\IssuedInvitationToken;
use App\Support\RegistrationDeadline;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class CreateInvitation
{
    public function __construct(private readonly InvitationTokenService $tokens) {}

    public function handle(string $email, User $inviter): IssuedInvitationToken
    {
        $email = trim($email);
        $normalized = mb_strtolower($email);

        $status = InvitationStatus::query()->where('code', 'PENDING_SEND')->first();
        if ($status === null) {
            throw new RuntimeException('Invitation status lookup is not seeded.');
        }

        try {
            return DB::transaction(function () use ($email, $normalized, $inviter, $status) {
                if (Invitation::query()->where('email_normalized', $normalized)->exists()) {
                    throw new DuplicateInvitationException($normalized);
                }

                $invitation = Invitation::create([
                    'email' => $email,
                    'email_normalized' => $normalized,
                    'status_id' => $status->id,
                    'invited_by_user_id' => $inviter->id,
                ]);

                return $this->tokens->issue($invitation, RegistrationDeadline::resolve());
            });
        } catch (UniqueConstraintViolationException) {
            throw new DuplicateInvitationException($normalized);
        }
    }
}
