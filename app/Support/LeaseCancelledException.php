<?php

namespace App\Support;

use LogicException;

/**
 * The lease was cancelled after the policy check but before the write took its lock.
 */
final class LeaseCancelledException extends LogicException
{
    public function __construct()
    {
        parent::__construct('This lease was cancelled.');
    }
}
