<?php

namespace App\Support;

use App\Models\Invitation;
use App\Models\InvitationToken;
use App\Models\Registration;
use Carbon\CarbonImmutable;

final class InvitationResolution
{
    public const ATTRIBUTE = 'invitation.resolution';

    public const STATE_OPEN = 'open';

    public const STATE_REGISTERED = 'registered';

    public const STATE_CLOSED = 'closed';

    public const STATE_UNAVAILABLE = 'unavailable';

    private function __construct(
        public readonly string $state,
        public readonly ?Invitation $invitation = null,
        public readonly ?InvitationToken $token = null,
        public readonly ?Registration $registration = null,
        public readonly ?CarbonImmutable $deadlineAt = null,
    ) {}

    public static function open(Invitation $invitation, InvitationToken $token, CarbonImmutable $deadlineAt): self
    {
        return new self(self::STATE_OPEN, $invitation, $token, null, $deadlineAt);
    }

    public static function registered(Invitation $invitation, InvitationToken $token, Registration $registration): self
    {
        return new self(self::STATE_REGISTERED, $invitation, $token, $registration);
    }

    public static function closed(?CarbonImmutable $deadlineAt = null): self
    {
        return new self(self::STATE_CLOSED, deadlineAt: $deadlineAt);
    }

    public static function unavailable(): self
    {
        return new self(self::STATE_UNAVAILABLE);
    }

    public function withInvitation(Invitation $invitation): self
    {
        return new self($this->state, $invitation, $this->token, $this->registration, $this->deadlineAt);
    }
}
