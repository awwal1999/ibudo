<?php

namespace App\Modules\Tenancy\Exceptions;

use InvalidArgumentException;

final class BillingStartNotAllowedException extends InvalidArgumentException
{
    public function __construct()
    {
        parent::__construct('A lease that has not started yet is billed from its start.');
    }
}
