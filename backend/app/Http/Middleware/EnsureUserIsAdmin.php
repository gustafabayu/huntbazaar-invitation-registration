<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserIsAdmin
{
    /**
     * Admin-capable role codes. DEC-013 (role hierarchy) is open; both seeded
     * admin roles are accepted without imposing a hierarchy.
     */
    public const ADMIN_ROLE_CODES = ['ADMIN', 'SUPER_ADMIN'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null) {
            return $request->expectsJson()
                ? new JsonResponse(['message' => 'Unauthenticated.'], 401)
                : new RedirectResponse(route('admin.login'));
        }

        if ($user->status?->code !== 'ACTIVE') {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return $request->expectsJson()
                ? new JsonResponse(['message' => 'Unauthenticated.'], 401)
                : new RedirectResponse(route('admin.login'));
        }

        if (! in_array($user->role?->code, self::ADMIN_ROLE_CODES, true)) {
            return $request->expectsJson()
                ? new JsonResponse(['message' => 'Forbidden.'], 403)
                : abort(403);
        }

        return $next($request);
    }
}
