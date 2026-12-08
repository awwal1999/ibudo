<?php

use App\Modules\Payments\Http\Controllers\LeaseAccountController;
use App\Modules\Payments\Http\Controllers\LeaseCancellationController;
use App\Modules\Payments\Http\Controllers\PaymentController;
use App\Modules\Payments\Http\Controllers\PaymentListController;
use Illuminate\Support\Facades\Route;

// Landlord-context routes. The provider wraps this file in the landlord middleware stack.
Route::get('leases/{lease}', [LeaseAccountController::class, 'show'])
    ->whereNumber('lease')
    ->name('leases.show');
Route::post('leases/{lease}/cancel', LeaseCancellationController::class)
    ->whereNumber('lease')
    ->name('leases.cancel');
Route::post('leases/{lease}/payments', [PaymentController::class, 'store'])
    ->whereNumber('lease')
    ->middleware('throttle:30,1')
    ->name('payments.store');
Route::post('payments/{payment}/reverse', [PaymentController::class, 'reverse'])
    ->whereNumber('payment')
    ->name('payments.reverse');
Route::get('payments/{payment}/proof', [PaymentController::class, 'proof'])
    ->whereNumber('payment')
    ->name('payments.proof');
Route::get('payments', [PaymentListController::class, 'index'])->name('payments.index');
// "export" is a JS reserved word, so the route name avoids it for Wayfinder.
Route::get('payments/export', [PaymentListController::class, 'csv'])->name('payments.csv');
