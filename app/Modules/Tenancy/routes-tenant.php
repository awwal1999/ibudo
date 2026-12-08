<?php

use App\Modules\Tenancy\Http\Controllers\MyHomesController;
use Illuminate\Support\Facades\Route;

// Tenant-role routes. Never behind landlord.context; scoped by tenants.user_id.
Route::get('my-homes', MyHomesController::class)->name('tenant.homes');
