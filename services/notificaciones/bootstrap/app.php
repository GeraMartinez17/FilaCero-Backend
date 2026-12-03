<?php

use App\Console\Commands\PruneFailedNotifications;
use App\Exceptions\ApiException;
use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\AuthenticateJwt;
use App\Http\Middleware\RequireRole;
use App\Http\Middleware\VerifyInternalKey;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api/v1',
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
    )
    ->withCommands([
        PruneFailedNotifications::class,
    ])
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->append(AssignRequestId::class);
        $middleware->alias([
            'auth.jwt' => AuthenticateJwt::class,
            'internal.key' => VerifyInternalKey::class,
            'role' => RequireRole::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request, Throwable $exception): bool => true
        );

        $exceptions->render(function (Throwable $exception, Request $request) {
            if ($exception instanceof ApiException) {
                return response()->json([
                    'error' => [
                        'code' => $exception->errorCode,
                        'message' => $exception->getMessage(),
                        'details' => $exception->details,
                    ],
                    'request_id' => $request->attributes->get('request_id') ?? (string) Str::uuid(),
                ], $exception->status);
            }

            $status = match (true) {
                $exception instanceof ValidationException => 422,
                $exception instanceof AuthenticationException => 401,
                $exception instanceof AuthorizationException => 403,
                $exception instanceof ModelNotFoundException => 404,
                $exception instanceof HttpExceptionInterface => $exception->getStatusCode(),
                default => 500,
            };

            $code = match ($status) {
                400 => 'BAD_REQUEST',
                401 => 'UNAUTHENTICATED',
                403 => 'FORBIDDEN',
                404 => 'NOT_FOUND',
                409 => 'INVALID_STATE',
                413 => 'PAYLOAD_TOO_LARGE',
                422 => 'VALIDATION_ERROR',
                429 => 'TOO_MANY_REQUESTS',
                default => 'SERVER_ERROR',
            };

            $message = match ($status) {
                400 => 'La solicitud no es válida.',
                401 => 'Se requiere autenticación.',
                403 => 'No tienes permiso para realizar esta acción.',
                404 => 'Recurso no encontrado.',
                409 => 'La solicitud entra en conflicto con el estado actual.',
                413 => 'La solicitud es demasiado grande.',
                422 => 'Los datos enviados no son válidos.',
                429 => 'Demasiadas peticiones. Intenta de nuevo en un momento.',
                default => 'Ocurrió un error interno.',
            };

            return response()->json([
                'error' => [
                    'code' => $code,
                    'message' => $message,
                    'details' => $exception instanceof ValidationException ? $exception->errors() : null,
                ],
                'request_id' => $request->attributes->get('request_id') ?? (string) Str::uuid(),
            ], $status);
        });
    })->create();
