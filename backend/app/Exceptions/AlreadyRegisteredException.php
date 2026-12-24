<?php

namespace App\Exceptions;

use RuntimeException;

class AlreadyRegisteredException extends RuntimeException
{
    public function __construct(public readonly string $email)
    {
        parent::__construct('This invitation has already been used for registration.');
    }
}
