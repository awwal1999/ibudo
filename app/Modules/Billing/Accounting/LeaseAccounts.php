<?php

namespace App\Modules\Billing\Accounting;

use App\Modules\Ledger\Accounts\LedgerAccounts;
use App\Modules\Ledger\Enums\AccountKind;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Queries\Balances;
use App\Modules\Tenancy\Models\Lease;
use App\Support\Money;

/**
 * Ledger accounts behind a lease: the tenant's receivable (one per lease) and the landlord's payable (one per
 * landlord). Owner types are plain strings so the Ledger module never knows about leases or landlords.
 */
final class LeaseAccounts
{
    public const OWNER_LEASE = 'lease';

    public const OWNER_LANDLORD = 'landlord';

    public function __construct(
        private readonly LedgerAccounts $accounts,
        private readonly Balances $balances,
    ) {}

    public function receivable(Lease $lease): LedgerAccount
    {
        return $this->accounts->resolve(self::OWNER_LEASE, $lease->id, AccountKind::TenantReceivable, $lease->rent->currency);
    }

    public function payable(Lease $lease): LedgerAccount
    {
        return $this->accounts->resolve(self::OWNER_LANDLORD, $lease->landlord_id, AccountKind::LandlordPayable, $lease->rent->currency);
    }

    /**
     * Positive: the tenant owes. Negative: the tenant has credit.
     */
    public function receivableBalance(Lease $lease): Money
    {
        return $this->balances->ofOwner(self::OWNER_LEASE, $lease->id, AccountKind::TenantReceivable, $lease->rent->currency);
    }
}
