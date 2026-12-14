<?php

namespace App\Exceptions;

use RuntimeException;

class DuplicateInvitationException extends RuntimeException
{
    public function __construct(public readonly string $normalizedEmail)
    {
        parent::__construct('An active invitation already exists for this email.');
    }
}
