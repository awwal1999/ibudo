<?php

namespace App\Modules\Tenancy\Events;

use App\Modules\Tenancy\Models\Lease;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched inside the lease-creation transaction, so listeners run atomically with the insert.
 */
final class LeaseCreated
{
    use Dispatchable;

    public function __construct(public readonly Lease $lease) {}
}
