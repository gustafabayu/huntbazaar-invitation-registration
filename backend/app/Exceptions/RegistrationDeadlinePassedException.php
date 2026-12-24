<?php

namespace App\Exceptions;

use RuntimeException;

class RegistrationDeadlinePassedException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The registration deadline has passed.');
    }
}
