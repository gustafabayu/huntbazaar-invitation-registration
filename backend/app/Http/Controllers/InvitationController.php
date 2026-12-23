<?php

namespace App\Http\Controllers;

use App\Models\Designer;
use App\Models\GenderOption;
use App\Support\EventConfiguration;
use App\Support\InvitationResolution;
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
}
