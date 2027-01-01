<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\UserStatus;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class LoginController extends Controller
{
    public function showLoginForm(): View
    {
        return view('admin.login');
    }

    public function login(Request $request, AuditLogger $audit): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required'],
        ]);

        $credentials['email'] = strtolower($credentials['email']);

        if (Auth::attempt($credentials)) {
            $user = Auth::user();

            $activeStatus = UserStatus::where('code', 'ACTIVE')->first();
            if (! $activeStatus || $user->status_id !== $activeStatus->id) {
                $audit->record(
                    $user,
                    'admin.login',
                    'user',
                    $user->getKey(),
                    'FAILURE',
                    reason: 'ACCOUNT_NOT_ACTIVE',
                );

                Auth::logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return back()->withErrors([
                    'email' => 'The provided credentials do not match our records.',
                ])->onlyInput('email');
            }

            $user->update(['last_login_at' => now()]);

            $request->session()->regenerate();

            $audit->record($user, 'admin.login', 'user', $user->getKey(), 'SUCCESS');

            return redirect()->intended('/admin/dashboard');
        }

        $audit->record(
            null,
            'admin.login',
            'user',
            'unknown',
            'FAILURE',
            reason: 'INVALID_CREDENTIALS',
        );

        return back()->withErrors([
            'email' => 'The provided credentials do not match our records.',
        ])->onlyInput('email');
    }

    public function logout(Request $request, AuditLogger $audit): RedirectResponse
    {
        $user = $request->user();

        if ($user !== null) {
            $audit->record($user, 'admin.logout', 'user', $user->getKey(), 'SUCCESS');
        }

        Auth::logout();

        $request->session()->invalidate();

        $request->session()->regenerateToken();

        return redirect('/admin/login');
    }
}
