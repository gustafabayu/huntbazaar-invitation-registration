<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class RequestCorrelationId
{
    public const ATTRIBUTE = 'request_id';

    public function handle(Request $request, Closure $next): Response
    {
        $requestId = self::getOrCreate($request);

        Log::withoutContext();
        Log::withContext(['request_id' => $requestId]);

        try {
            $response = $next($request);
        } finally {
            Log::withoutContext();
        }

        $response->headers->set('X-Request-ID', $requestId);

        return $response;
    }

    public static function getOrCreate(Request $request): string
    {
        $requestId = $request->attributes->get(self::ATTRIBUTE);

        if (! is_string($requestId)) {
            $requestId = (string) Str::uuid();
            $request->attributes->set(self::ATTRIBUTE, $requestId);
        }

        return $requestId;
    }
}
