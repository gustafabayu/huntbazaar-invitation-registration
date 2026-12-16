<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Invitations\CreateInvitation;
use App\Exceptions\DuplicateInvitationException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreInvitationRequest;
use App\Models\Invitation;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class InvitationController extends Controller
{
    public function show(Invitation $invitation): View
    {
        $invitation->load([
            'status',
            'invitedBy',
            'registration',
            'emailDeliveries' => fn ($query) => $query->with('status')->orderByDesc('id'),
        ]);

        return view('admin.invitations.show', ['invitation' => $invitation]);
    }

    public function store(StoreInvitationRequest $request, CreateInvitation $create): RedirectResponse
    {
        try {
            $issued = $create->handle((string) $request->validated('email'), $request->user());
        } catch (DuplicateInvitationException) {
            return back()
                ->withErrors(['email' => 'An active invitation already exists for this email.'])
                ->withInput();
        }

        return back()->with('status', 'Invitation created and queued for delivery to '.$issued->token->invitation->email.'.');
    }
}
