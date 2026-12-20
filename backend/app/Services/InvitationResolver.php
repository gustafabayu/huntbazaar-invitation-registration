<?php

namespace App\Services;

use App\Models\Invitation;
use App\Support\InvitationResolution;
use App\Support\RegistrationDeadline;

class InvitationResolver
{
    private const RAW_TOKEN_PATTERN = '/^[A-Za-z0-9_-]{43}\z/';

    public function __construct(private readonly InvitationTokenService $tokens) {}

    public function resolve(string $rawToken): InvitationResolution
    {
        if (preg_match(self::RAW_TOKEN_PATTERN, $rawToken) !== 1) {
            return InvitationResolution::unavailable();
        }

        $token = $this->tokens->lookup($rawToken);

        if ($token === null) {
            return InvitationResolution::unavailable();
        }

        $invitation = Invitation::query()
            ->with(['status', 'registration'])
            ->find($token->invitation_id);

        if ($invitation === null || $invitation->status === null) {
            return InvitationResolution::unavailable();
        }

        $statusCode = $invitation->status->code;

        if ($token->revoked_at !== null || $statusCode === 'REVOKED') {
            return InvitationResolution::unavailable();
        }

        $registration = $invitation->registration;
        $now = now();

        // DEC-021: expired tokens may still read the existing confirmation (read-only).
        if ($registration !== null || $statusCode === 'REGISTERED') {
            if ($registration === null) {
                return InvitationResolution::unavailable();
            }

            return InvitationResolution::registered($invitation, $token, $registration);
        }

        if ($token->used_at !== null) {
            return InvitationResolution::unavailable();
        }

        if ($token->expires_at->lte($now) || $statusCode === 'EXPIRED') {
            return InvitationResolution::closed();
        }

        if (! in_array($statusCode, ['PENDING_SEND', 'SENT', 'OPENED'], true)) {
            return InvitationResolution::unavailable();
        }

        $deadline = RegistrationDeadline::resolve();

        if ($deadline->lte($now)) {
            return InvitationResolution::closed($deadline);
        }

        return InvitationResolution::open($invitation, $token, $deadline);
    }
}
