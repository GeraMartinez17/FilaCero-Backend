<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

Route::prefix('auth')->group(function () {
    Route::post('/register', [AuthController::class, 'registerMobile'])->middleware('throttle:10,1');
    Route::post('/login', [AuthController::class, 'loginMobile'])->middleware('throttle:10,1');
    Route::post('/refresh', [AuthController::class, 'refreshMobile'])->middleware('throttle:10,1');
    Route::post('/logout', [AuthController::class, 'logoutMobile'])->middleware('auth.jwt');
    Route::get('/me', [UserController::class, 'me'])->middleware('auth.jwt');

    Route::prefix('web')->group(function () {
        Route::post('/register', [AuthController::class, 'registerWeb'])->middleware('throttle:10,1');
        Route::post('/login', [AuthController::class, 'loginWeb'])->middleware('throttle:10,1');
        Route::post('/refresh', [AuthController::class, 'refreshWeb'])->middleware('throttle:10,1');
        Route::post('/logout', [AuthController::class, 'logoutWeb']);
    });
});

Route::middleware(['auth.jwt'])->group(function () {
    Route::put('/users/me', [UserController::class, 'updateMe']);
    Route::put('/users/me/password', [UserController::class, 'updateMyPassword']);

    Route::middleware('role:admin')->group(function () {
        Route::post('/users', [UserController::class, 'storeEmployee']);
        Route::get('/users', [UserController::class, 'index']);
        Route::get('/users/{id}', [UserController::class, 'showEmployee'])->whereNumber('id');
        Route::patch('/users/{id}', [UserController::class, 'updateEmployee'])->whereNumber('id');
        Route::put('/users/{id}/password', [UserController::class, 'resetEmployeePassword'])->whereNumber('id');
    });
});
