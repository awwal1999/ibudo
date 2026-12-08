<?php

use App\Modules\Portfolio\Http\Controllers\LandlordContextController;
use Illuminate\Support\Facades\Route;

// Manager-only routes outside landlord.context: choose which landlord to act for.
Route::get('switch-landlord', [LandlordContextController::class, 'edit'])->name('landlord-context.edit');
Route::put('switch-landlord', [LandlordContextController::class, 'update'])->name('landlord-context.update');
