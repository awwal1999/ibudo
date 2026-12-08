<?php

namespace App\Modules\Billing\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched inside the issuing transaction (lease row locked) so credit allocation runs atomically.
 */
final class InvoicesIssued
{
    use Dispatchable;

    public function __construct(public readonly int $leaseId) {}
}
