<?php

namespace App\Modules\Payments\Exceptions;

use RuntimeException;

final class PaymentNotReversibleException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('This payment has already been reversed.');
    }
}
