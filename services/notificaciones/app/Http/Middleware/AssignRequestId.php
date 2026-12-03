<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class AssignRequestId
{
    public function handle(Request $request, Closure $next): Response
    {
        $requestId = $request->header('X-Filacero-Request-Id');

        if (! is_string($requestId) || ! preg_match('/\A[A-Za-z0-9._:-]{1,128}\z/', $requestId)) {
            $requestId = (string) Str::uuid();
        }

        $request->attributes->set('request_id', $requestId);
        $request->headers->set('X-Filacero-Request-Id', $requestId);
        Log::withContext(['request_id' => $requestId]);

        return $next($request)->header('X-Request-Id', $requestId);
    }
}
