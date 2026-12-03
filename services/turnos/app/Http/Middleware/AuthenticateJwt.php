<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Support\JwtTokenVerifier;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateJwt
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();

        if (! is_string($token) || $token === '') {
            throw new ApiException(401, 'UNAUTHENTICATED', 'Se requiere autenticación.');
        }

        $claims = app(JwtTokenVerifier::class)->decode($token);
        $request->attributes->set('auth_user', $claims);
        $request->setUserResolver(fn () => $claims);

        return $next($request);
    }
}
