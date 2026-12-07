<?php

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
