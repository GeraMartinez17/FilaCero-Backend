<?php

use App\Http\Controllers\NotificationController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth.jwt', 'role:client'])
    ->get('/notifications/me', [NotificationController::class, 'index']);
