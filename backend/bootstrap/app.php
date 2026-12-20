<?php

use App\Http\Middleware\EnsureUserIsAdmin;
use App\Http\Middleware\RequestCorrelationId;
use App\Http\Middleware\ResolveInvitationToken;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(RequestCorrelationId::class);
        $middleware->alias([
            'admin' => EnsureUserIsAdmin::class,
            'invitation.token' => ResolveInvitationToken::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        $exceptions->report(function (Throwable $exception): bool {
            $request = request();
            $context = [
                'exception_class' => $exception::class,
                'exception_file' => basename($exception->getFile()),
                'exception_line' => $exception->getLine(),
            ];
            $requestId = $request->attributes->get(RequestCorrelationId::ATTRIBUTE);

            if (is_string($requestId)) {
                $context['request_id'] = $requestId;
            }

            Log::error('Unhandled application exception', $context);

            return false;
        });

        $exceptions->render(function (Throwable $exception, Request $request) {
            if ($exception instanceof AuthenticationException
                || $exception instanceof HttpResponseException
                || $exception instanceof ValidationException) {
                return null;
            }

            $status = $exception instanceof HttpExceptionInterface
                ? $exception->getStatusCode()
                : 500;

            if ($status < 500) {
                return null;
            }

            $requestId = RequestCorrelationId::getOrCreate($request);

            $response = $request->is('api/*') || $request->expectsJson()
                ? response()->json([
                    'message' => 'An unexpected error occurred.',
                    'request_id' => $requestId,
                ], $status)
                : response()->view('errors.500', ['requestId' => $requestId], $status);

            return $response;
        });

        $exceptions->respond(function (Response $response, Throwable $exception, Request $request) {
            $response->headers->set('X-Request-ID', RequestCorrelationId::getOrCreate($request));

            $route = $request->route();
            $routeMiddleware = $route instanceof Route ? $route->gatherMiddleware() : [];

            if (in_array('invitation.token', $routeMiddleware, true)
                || in_array(ResolveInvitationToken::class, $routeMiddleware, true)) {
                $response->headers->set('Referrer-Policy', 'no-referrer');
                $response->headers->set('Cache-Control', 'private, no-store');
            }

            return $response;
        });
    })->create();
