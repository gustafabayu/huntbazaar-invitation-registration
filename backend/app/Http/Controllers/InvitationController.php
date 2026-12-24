<?php

namespace App\Http\Controllers;

use App\Actions\Registrations\RegisterInvitee;
use App\Exceptions\AlreadyRegisteredException;
use App\Exceptions\RegistrationDeadlinePassedException;
use App\Http\Requests\Invitee\StoreRegistrationRequest;
use App\Models\Designer;
use App\Models\GenderOption;
use App\Support\EventConfiguration;
use App\Support\InvitationResolution;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class InvitationController extends Controller
{
    public function show(Request $request): View
    {
        /** @var InvitationResolution $resolution */
        $resolution = $request->attributes->get(InvitationResolution::ATTRIBUTE);

        $genderOptions = $resolution->state === InvitationResolution::STATE_OPEN
            ? GenderOption::query()
                ->where('is_active', true)
                ->orderBy('display_order')
                ->orderBy('label')
                ->get(['id', 'label'])
            : collect();

        $designers = $resolution->state === InvitationResolution::STATE_OPEN
            ? Designer::query()
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name'])
            : collect();

        $eventDate = EventConfiguration::date();

        return view('invitation.show', [
            'resolution' => $resolution,
            'genderOptions' => $genderOptions,
            'designers' => $designers,
            'eventName' => (string) config('huntbazaar.event.name', 'HUNTBAZAAR'),
            'eventDate' => $eventDate?->format('Y-m-d'),
            'eventDateDisplay' => $eventDate?->format('F j, Y'),
        ]);
    }

    public function store(StoreRegistrationRequest $request): RedirectResponse
    {
        /** @var InvitationResolution $resolution */
        $resolution = $request->attributes->get(InvitationResolution::ATTRIBUTE);

        $token = $request->route('token');

        // Only open invitations can be registered; anything else falls back to
        // the read-only page (already registered, closed, unavailable).
        if ($resolution->state !== InvitationResolution::STATE_OPEN || $resolution->invitation === null) {
            return redirect()->route('invitation.show', ['token' => $token]);
        }

        $invitation = $resolution->invitation;
        $validated = $request->validated();

        try {
            app(RegisterInvitee::class)->handle($invitation, $validated);
        } catch (AlreadyRegisteredException) {
            // Concurrent submit already won (REG-008): show the confirmation.
            return redirect()->route('invitation.show', ['token' => $token]);
        } catch (RegistrationDeadlinePassedException) {
            return redirect()->route('invitation.show', ['token' => $token])
                ->withErrors(['registration' => 'The registration deadline has passed.']);
        }

        return redirect()->route('invitation.show', ['token' => $token]);
    }
}
