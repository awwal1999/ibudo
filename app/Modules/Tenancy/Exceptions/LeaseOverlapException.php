<?php

namespace App\Modules\Tenancy\Exceptions;

use RuntimeException;

final class LeaseOverlapException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('This unit already has a lease in that period.');
    }
}
