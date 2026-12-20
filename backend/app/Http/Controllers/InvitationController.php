<?php

namespace App\Http\Controllers;

use App\Support\InvitationResolution;
use Illuminate\Http\Request;
use Illuminate\View\View;

class InvitationController extends Controller
{
    public function show(Request $request): View
    {
        /** @var InvitationResolution $resolution */
        $resolution = $request->attributes->get(InvitationResolution::ATTRIBUTE);

        return view('invitation.show', ['resolution' => $resolution]);
    }
}
