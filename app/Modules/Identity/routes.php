<?php

use App\Modules\Identity\Http\Controllers\ActiveRoleController;
use App\Modules\Identity\Http\Controllers\InviteController;
use App\Modules\Identity\Http\Controllers\InviteRegistrationController;
use App\Modules\Identity\Http\Controllers\PasswordResetController;
use App\Modules\Identity\Http\Controllers\PhoneVerificationController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth')->group(function () {
    Route::get('verify-phone', [PhoneVerificationController::class, 'show'])->name('phone.verification.notice');
    Route::post('verify-phone/send', [PhoneVerificationController::class, 'send'])
        ->middleware('throttle:6,1')
        ->name('phone.verification.send');
    Route::post('verify-phone', [PhoneVerificationController::class, 'verify'])
        ->middleware('throttle:10,1')
        ->name('phone.verification.verify');
});

Route::middleware('guest')->group(function () {
    Route::get('forgot-password', [PasswordResetController::class, 'create'])->name('password.request');
    Route::post('forgot-password', [PasswordResetController::class, 'sendCode'])
        ->middleware('throttle:6,1')
        ->name('password.email');
    Route::get('reset-password', [PasswordResetController::class, 'edit'])->name('password.reset');
    Route::post('reset-password', [PasswordResetController::class, 'update'])
        ->middleware('throttle:10,1')
        ->name('password.update');
});

Route::middleware(['auth', 'phone.verified'])->group(function () {
    Route::put('active-role', [ActiveRoleController::class, 'update'])->name('active-role.update');
});

Route::get('invites/{token}', [InviteController::class, 'show'])
    ->middleware('throttle:30,1')
    ->name('invites.show');
Route::post('invites/{token}/accept', [InviteController::class, 'accept'])
    ->middleware(['auth', 'phone.verified', 'throttle:10,1'])
    ->name('invites.accept');
Route::post('invites/{token}/logout', [InviteController::class, 'logout'])
    ->middleware(['auth', 'throttle:10,1'])
    ->name('invites.logout');

Route::middleware('guest')->group(function () {
    Route::get('invites/{token}/register', [InviteRegistrationController::class, 'create'])
        ->middleware('throttle:30,1')
        ->name('invites.register');
    Route::post('invites/{token}/register', [InviteRegistrationController::class, 'store'])
        ->middleware('throttle:6,1')
        ->name('invites.register.store');
});
