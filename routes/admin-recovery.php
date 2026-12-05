<?php

use App\Http\Controllers\Admin\OwnerPasswordRecoveryController;
use Illuminate\Support\Facades\Route;

Route::get('admin/recover-password', [OwnerPasswordRecoveryController::class, 'showRecovery'])->middleware('throttle:30,1');
Route::post('admin/recover-password/reset', [OwnerPasswordRecoveryController::class, 'recover'])->middleware('throttle:5,1')->block();

Route::prefix('admin/security/password')->middleware(\Illuminate\Session\Middleware\AuthenticateSession::class)->group(function () {
    Route::get('/', [OwnerPasswordRecoveryController::class, 'show']);
    Route::post('/link', [OwnerPasswordRecoveryController::class, 'issue'])->middleware('throttle:2,1')->block();
    Route::post('/reset', [OwnerPasswordRecoveryController::class, 'reset'])->middleware('throttle:5,1')->block();
});
