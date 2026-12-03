<?php

use App\Http\Controllers\EstablishmentController;
use App\Http\Controllers\EstablishmentStaffController;
use App\Http\Controllers\ServiceController;
use App\Http\Controllers\TicketController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth.jwt'])->group(function () {
    Route::get('/establishments', [EstablishmentController::class, 'index'])->middleware('role:admin,employee,client');
    Route::post('/establishments', [EstablishmentController::class, 'store'])->middleware('role:admin');
    Route::get('/establishments/{id}', [EstablishmentController::class, 'show'])->whereNumber('id')->middleware('role:admin,employee,client');
    Route::put('/establishments/{id}', [EstablishmentController::class, 'update'])->whereNumber('id')->middleware('role:admin');
    Route::delete('/establishments/{id}', [EstablishmentController::class, 'destroy'])->whereNumber('id')->middleware('role:admin');
    Route::patch('/establishments/{id}/accepting', [EstablishmentController::class, 'accepting'])->whereNumber('id')->middleware('role:admin,employee');

    Route::get('/establishments/{id}/staff', [EstablishmentStaffController::class, 'index'])->whereNumber('id')->middleware('role:admin');
    Route::post('/establishments/{id}/staff', [EstablishmentStaffController::class, 'store'])->whereNumber('id')->middleware('role:admin');
    Route::delete('/establishments/{id}/staff/{userId}', [EstablishmentStaffController::class, 'destroy'])->whereNumber('id')->whereNumber('userId')->middleware('role:admin');

    Route::get('/establishments/{id}/services', [ServiceController::class, 'index'])->whereNumber('id')->middleware('role:admin,employee,client');
    Route::post('/establishments/{id}/services', [ServiceController::class, 'store'])->whereNumber('id')->middleware('role:admin');
    Route::put('/services/{id}', [ServiceController::class, 'update'])->whereNumber('id')->middleware('role:admin');
    Route::delete('/services/{id}', [ServiceController::class, 'destroy'])->whereNumber('id')->middleware('role:admin');

    Route::post('/tickets', [TicketController::class, 'store'])->middleware('role:client');
    Route::get('/tickets/me', [TicketController::class, 'mine'])->middleware('role:client');
    Route::get('/tickets/me/active', [TicketController::class, 'active'])->middleware('role:client');
    Route::get('/tickets/{id}', [TicketController::class, 'show'])->whereNumber('id')->middleware('role:admin,employee,client');
    Route::patch('/tickets/{id}/cancel', [TicketController::class, 'cancel'])->whereNumber('id')->middleware('role:admin,employee,client');

    Route::get('/establishments/{id}/queue', [TicketController::class, 'queue'])->whereNumber('id')->middleware('role:admin,employee');
    Route::post('/establishments/{id}/queue/call-next', [TicketController::class, 'callNext'])->whereNumber('id')->middleware('role:admin,employee');
    Route::post('/tickets/{id}/start', [TicketController::class, 'start'])->whereNumber('id')->middleware('role:admin,employee');
    Route::post('/tickets/{id}/complete', [TicketController::class, 'complete'])->whereNumber('id')->middleware('role:admin,employee');
    Route::post('/tickets/{id}/no-show', [TicketController::class, 'noShow'])->whereNumber('id')->middleware('role:admin,employee');
    Route::get('/establishments/{id}/tickets', [TicketController::class, 'establishmentHistory'])->whereNumber('id')->middleware('role:admin,employee');
    Route::get('/establishments/{id}/stats', [TicketController::class, 'stats'])->whereNumber('id')->middleware('role:admin');
});
