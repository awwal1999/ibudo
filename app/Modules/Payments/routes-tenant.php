<?php

use App\Modules\Payments\Http\Controllers\TenantLeaseController;
use Illuminate\Support\Facades\Route;

// Tenant-role routes. Never behind landlord.context; scoped by tenants.user_id.
Route::get('my-homes/{lease}', TenantLeaseController::class)
    ->whereNumber('lease')
    ->name('tenant.leases.show');
