<?php

use App\Http\Controllers\InternalUserController;
use App\Http\Middleware\VerifyInternalKey;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

Route::get('/internal/users/{id}', [InternalUserController::class, 'show'])
    ->middleware(VerifyInternalKey::class)
    ->whereNumber('id');

Route::get('/internal/health/{servicio}', function (string $servicio) {
    abort_unless($servicio === config('app.service_name'), 404);

    try {
        DB::connection()->select('select 1');
    } catch (QueryException|PDOException $exception) {
        report($exception);

        return response()->json([
            'error' => [
                'code' => 'SERVICE_UNAVAILABLE',
                'message' => 'Servicio no disponible. Intenta de nuevo en un momento.',
                'details' => null,
            ],
            'request_id' => request()->attributes->get('request_id'),
        ], 503);
    }

    return response()->json(['status' => 'ok']);
});
