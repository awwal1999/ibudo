<?php

namespace App\Modules\Billing\Policies;

use App\Models\User;
use App\Modules\Billing\Models\ChargeTemplate;
use App\Modules\Tenancy\Models\Lease;

class ChargeTemplatePolicy
{
    public function __construct(private readonly LeaseCharges $charges) {}

    public function create(User $user, Lease $lease): bool
    {
        return ! $lease->isCancelled() && $this->charges->allowed($user, $lease);
    }

    public function update(User $user, ChargeTemplate $template): bool
    {
        return $this->charges->allowed($user, $template->lease);
    }

    public function delete(User $user, ChargeTemplate $template): bool
    {
        return $this->charges->allowed($user, $template->lease);
    }
}
