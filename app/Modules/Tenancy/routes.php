<?php

use App\Modules\Tenancy\Http\Controllers\LeaseController;
use App\Modules\Tenancy\Http\Controllers\LeaseLateFeeController;
use App\Modules\Tenancy\Http\Controllers\TenantController;
use App\Modules\Tenancy\Http\Controllers\TenantInviteController;
use Illuminate\Support\Facades\Route;

// Landlord-context routes. The provider wraps this file in the landlord middleware stack.
Route::resource('tenants', TenantController::class)
    ->where(['tenant' => '[0-9]+']);
Route::post('tenants/{tenant}/invite', [TenantInviteController::class, 'store'])
    ->whereNumber('tenant')
    ->middleware('throttle:10,1')
    ->name('tenants.invite.store');
Route::delete('tenants/{tenant}/invite', [TenantInviteController::class, 'destroy'])->whereNumber('tenant')->name('tenants.invite.destroy');

Route::get('leases/create', [LeaseController::class, 'create'])->name('leases.create');
Route::post('leases', [LeaseController::class, 'store'])->name('leases.store');
Route::post('leases/{lease}/end', [LeaseController::class, 'end'])->whereNumber('lease')->name('leases.end');

Route::put('leases/{lease}/late-fee', [LeaseLateFeeController::class, 'update'])
    ->whereNumber('lease')
    ->name('leases.late-fee.update');
