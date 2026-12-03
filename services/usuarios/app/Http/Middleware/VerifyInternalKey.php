<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifyInternalKey
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('jwt.internal_key_turnos_usuarios');
        $provided = (string) $request->header('X-Internal-Key', '');

        if ($expected === '' || $provided === '' || ! hash_equals($expected, $provided)) {
            throw new ApiException(401, 'INTERNAL_KEY_INVALID', 'La clave interna no es válida.');
        }

        return $next($request);
    }
}
