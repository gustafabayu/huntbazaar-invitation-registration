<?php

namespace App\Support;

use App\Models\InvitationToken;

final readonly class IssuedInvitationToken
{
    public function __construct(
        public string $rawToken,
        public InvitationToken $token,
    ) {}
}
