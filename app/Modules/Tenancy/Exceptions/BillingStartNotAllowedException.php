<?php

namespace App\Modules\Tenancy\Exceptions;

use InvalidArgumentException;

final class BillingStartNotAllowedException extends InvalidArgumentException
{
    public function __construct(string $message = 'A lease that has not started yet is billed from its start.')
    {
        parent::__construct($message);
    }

    /**
     * The chosen billing start falls after the lease ends, so the lease would never be billed.
     */
    public static function nothingToBill(): self
    {
        return new self('Nothing left to bill on this lease. Choose another option.');
    }
}
