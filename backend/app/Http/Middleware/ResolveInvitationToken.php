<?php

namespace App\Http\Middleware;

use App\Exceptions\InvalidInvitationTransitionException;
use App\Services\InvitationResolver;
use App\Services\InvitationStatusService;
use App\Support\InvitationResolution;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ResolveInvitationToken
{
    public function __construct(
        private readonly InvitationResolver $resolver,
        private readonly InvitationStatusService $statuses,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $routeToken = $request->route('token');
        $rawToken = is_string($routeToken) ? $routeToken : '';
        $resolution = $this->resolver->resolve($rawToken);

        if ($errorResponse = $this->errorResponse($resolution)) {
            return $errorResponse;
        }

        if ($request->isMethod('GET')
            && $resolution->state === InvitationResolution::STATE_OPEN
            && $resolution->invitation?->status?->code === 'SENT') {
            try {
                $updated = $this->statuses->markOpened($resolution->invitation)->load('status');
                $resolution = $resolution->withInvitation($updated);
            } catch (InvalidInvitationTransitionException) {
                $resolution = $this->resolver->resolve($rawToken);

                if ($errorResponse = $this->errorResponse($resolution)) {
                    return $errorResponse;
                }
            }
        }

        $request->attributes->set(InvitationResolution::ATTRIBUTE, $resolution);

        return $this->secure($next($request));
    }

    private function errorResponse(InvitationResolution $resolution): ?Response
    {
        if ($resolution->state === InvitationResolution::STATE_UNAVAILABLE) {
            return $this->secure(response()->view('invitation.unavailable', [], 404));
        }

        if ($resolution->state === InvitationResolution::STATE_CLOSED) {
            return $this->secure(response()->view('invitation.closed', [], 410));
        }

        return null;
    }

    private function secure(Response $response): Response
    {
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
