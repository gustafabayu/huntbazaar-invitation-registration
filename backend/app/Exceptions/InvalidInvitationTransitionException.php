<?php

namespace App\Exceptions;

use RuntimeException;

class InvalidInvitationTransitionException extends RuntimeException
{
    public function __construct(public readonly string $fromCode, public readonly string $toCode)
    {
        parent::__construct("Invitation status transition {$fromCode} -> {$toCode} is not allowed.");
    }
}
