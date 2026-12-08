<?php

use App\Modules\Billing\Http\Controllers\ChargeTemplateController;
use App\Modules\Billing\Http\Controllers\InvoiceController;
use App\Modules\Billing\Http\Controllers\LateFeeController;
use Illuminate\Support\Facades\Route;

// Landlord-context routes. The provider wraps this file in the landlord middleware stack.
Route::post('leases/{lease}/charge-templates', [ChargeTemplateController::class, 'store'])
    ->whereNumber('lease')
    ->name('charge-templates.store');
Route::put('charge-templates/{chargeTemplate}', [ChargeTemplateController::class, 'update'])
    ->whereNumber('chargeTemplate')
    ->name('charge-templates.update');
Route::delete('charge-templates/{chargeTemplate}', [ChargeTemplateController::class, 'destroy'])
    ->whereNumber('chargeTemplate')
    ->name('charge-templates.destroy');

Route::post('leases/{lease}/invoices', [InvoiceController::class, 'store'])
    ->whereNumber('lease')
    ->name('invoices.store');
// "void" is a JS reserved word, so the route name avoids it for Wayfinder.
Route::post('invoices/{invoice}/void', [InvoiceController::class, 'markVoid'])
    ->whereNumber('invoice')
    ->name('invoices.mark-void');

Route::post('invoice-lines/{invoiceLine}/waive', [LateFeeController::class, 'waive'])
    ->whereNumber('invoiceLine')
    ->name('invoice-lines.waive');
