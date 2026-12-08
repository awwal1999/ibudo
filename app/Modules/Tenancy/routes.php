<?php

use App\Modules\Tenancy\Http\Controllers\LeaseController;
use App\Modules\Tenancy\Http\Controllers\TenantController;
use Illuminate\Support\Facades\Route;

// Landlord-context routes. The provider wraps this file in the landlord middleware stack.
Route::resource('tenants', TenantController::class);

Route::get('leases/create', [LeaseController::class, 'create'])->name('leases.create');
Route::post('leases', [LeaseController::class, 'store'])->name('leases.store');
Route::post('leases/{lease}/end', [LeaseController::class, 'end'])->name('leases.end');
