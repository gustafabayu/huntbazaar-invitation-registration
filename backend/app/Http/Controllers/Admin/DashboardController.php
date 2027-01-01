<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Invitation;
use App\Models\InvitationEmailDelivery;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function index(): View
    {
        $counts = Invitation::query()
            ->join('invitation_statuses', 'invitation_statuses.id', '=', 'invitations.status_id')
            ->groupBy('invitation_statuses.code')
            ->selectRaw('invitation_statuses.code as status_code, count(*) as total')
            ->toBase()
            ->pluck('total', 'status_code');

        $metrics = [
            'total' => (int) $counts->sum(),
            'pending_send' => (int) ($counts['PENDING_SEND'] ?? 0),
            'sent' => (int) ($counts['SENT'] ?? 0),
            'opened' => (int) ($counts['OPENED'] ?? 0),
            'registered' => (int) ($counts['REGISTERED'] ?? 0),
            'expired' => (int) ($counts['EXPIRED'] ?? 0),
            'revoked' => (int) ($counts['REVOKED'] ?? 0),
            'delivery_failures' => InvitationEmailDelivery::query()
                ->whereHas('status', fn ($query) => $query->where('code', 'FAILED'))
                ->count(),
        ];

        return view('admin.dashboard', ['metrics' => $metrics]);
    }
}
