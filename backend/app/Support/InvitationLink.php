<?php

namespace App\Support;

final class InvitationLink
{
    public static function for(string $rawToken): string
    {
        return url('/'.config('huntbazaar.invitation.path').'/'.$rawToken);
    }
}
