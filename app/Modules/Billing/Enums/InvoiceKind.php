<?php

namespace App\Modules\Billing\Enums;

enum InvoiceKind: string
{
    case Period = 'period';
    case OneOff = 'one_off';
}
