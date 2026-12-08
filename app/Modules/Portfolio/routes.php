<?php

use App\Modules\Portfolio\Http\Controllers\ManagerController;
use App\Modules\Portfolio\Http\Controllers\ManagerInviteController;
use App\Modules\Portfolio\Http\Controllers\PropertyController;
use App\Modules\Portfolio\Http\Controllers\UnitController;
use Illuminate\Support\Facades\Route;

// Landlord-context routes. The provider wraps this file in the landlord middleware stack.
Route::resource('properties', PropertyController::class);
Route::resource('properties.units', UnitController::class)
    ->shallow()
    ->only(['store', 'edit', 'update', 'destroy']);

// Owner-only (ManagerAssignmentPolicy).
Route::get('managers', [ManagerController::class, 'index'])->name('managers.index');
Route::get('managers/create', [ManagerController::class, 'create'])->name('managers.create');
Route::post('managers', [ManagerController::class, 'store'])->middleware('throttle:10,1')->name('managers.store');
Route::get('managers/{assignment}/edit', [ManagerController::class, 'edit'])->name('managers.edit');
Route::put('managers/{assignment}', [ManagerController::class, 'update'])->name('managers.update');
Route::delete('managers/{assignment}', [ManagerController::class, 'destroy'])->name('managers.destroy');
Route::post('manager-invites/{invite}/resend', [ManagerInviteController::class, 'resend'])
    ->middleware('throttle:10,1')
    ->name('manager-invites.resend');
Route::delete('manager-invites/{invite}', [ManagerInviteController::class, 'destroy'])->name('manager-invites.destroy');
