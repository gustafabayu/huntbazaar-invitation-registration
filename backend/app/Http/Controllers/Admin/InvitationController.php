<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Invitations\CreateInvitation;
use App\Exceptions\DuplicateInvitationException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreInvitationRequest;
use App\Models\AuditLog;
use App\Models\Invitation;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class InvitationController extends Controller
{
    public function index(): View
    {
        $invitations = Invitation::query()
            ->with(['status', 'registration'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        return view('admin.invitations.index', ['invitations' => $invitations]);
    }

    public function show(Invitation $invitation): View
    {
        $invitation->load([
            'status',
            'invitedBy',
            'registration',
            'emailDeliveries' => fn ($query) => $query->with('status')->orderByDesc('id'),
        ]);

        $auditLogs = AuditLog::query()
            ->with('actor')
            ->where(function ($query) use ($invitation): void {
                $query->where(function ($query) use ($invitation): void {
                    $query->where('resource_type', 'invitation')
                        ->where('resource_id', (string) $invitation->getKey());
                });

                if ($invitation->registration !== null) {
                    $query->orWhere(function ($query) use ($invitation): void {
                        $query->where('resource_type', 'registration')
                            ->where('resource_id', (string) $invitation->registration->getKey());
                    });
                }
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        return view('admin.invitations.show', [
            'invitation' => $invitation,
            'auditLogs' => $auditLogs,
        ]);
    }

    public function store(StoreInvitationRequest $request, CreateInvitation $create, AuditLogger $audit): RedirectResponse
    {
        try {
            $issued = $create->handle((string) $request->validated('email'), $request->user());
        } catch (DuplicateInvitationException) {
            $audit->record(
                $request->user(),
                'invitation.create',
                'invitation',
                'unknown',
                'FAILURE',
                reason: 'DUPLICATE_INVITATION',
            );

            return back()
                ->withErrors(['email' => 'An active invitation already exists for this email.'])
                ->withInput();
        }

        return back()->with('status', 'Invitation created and queued for delivery to '.$issued->token->invitation->email.'.');
    }
}
