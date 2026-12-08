<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('leases:sync-statuses')
    ->dailyAt('00:05')
    ->timezone((string) config('ibudo.timezone'))
    ->withoutOverlapping();

// After leases:sync-statuses so newly active leases are billed the same night.
Schedule::command('invoices:generate')
    ->dailyAt('00:10')
    ->timezone((string) config('ibudo.timezone'))
    ->withoutOverlapping();

// After invoices:generate so tonight's invoices are checked too. Locks each lease row first (same order as
// generation and allocation), so a manual run alongside the schedule is safe.
Schedule::command('invoices:mark-overdue')
    ->dailyAt('00:15')
    ->timezone((string) config('ibudo.timezone'))
    ->withoutOverlapping();
