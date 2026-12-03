<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireRole
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $claims = $request->attributes->get('auth_user');

        if ($claims === null || ! in_array($claims->role ?? null, $roles, true)) {
            throw new ApiException(403, 'FORBIDDEN', 'No tienes permiso para realizar esta acción.');
        }

        return $next($request);
    }
}
