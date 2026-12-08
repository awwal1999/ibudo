<?php

use App\Modules\Portfolio\Http\Controllers\PropertyController;
use App\Modules\Portfolio\Http\Controllers\UnitController;
use Illuminate\Support\Facades\Route;

// Landlord-context routes. The provider wraps this file in the landlord middleware stack.
Route::resource('properties', PropertyController::class);
Route::resource('properties.units', UnitController::class)
    ->shallow()
    ->only(['store', 'edit', 'update', 'destroy']);
