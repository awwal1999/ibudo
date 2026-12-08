<?php

namespace App\Modules\Ledger\Enums;

enum AccountKind: string
{
    case TenantReceivable = 'tenant_receivable';
    case LandlordPayable = 'landlord_payable';
    case PlatformFeeRevenue = 'platform_fee_revenue';
    case ProviderFeeExpense = 'provider_fee_expense';
    case CashOffline = 'cash_offline';
}
