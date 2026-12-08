<?php

namespace App\Modules\Ledger\Accounts;

use App\Modules\Ledger\Enums\AccountKind;
use App\Modules\Ledger\Models\LedgerAccount;

final class LedgerAccounts
{
    /**
     * The account for an owner/kind/currency, created on first use. Safe under concurrency: the unique index
     * plus firstOrCreate's savepoint-wrapped insert returns the existing row on a race.
     */
    public function resolve(string $ownerType, int $ownerId, AccountKind $kind, string $currency): LedgerAccount
    {
        return LedgerAccount::query()->firstOrCreate([
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'kind' => $kind->value,
            'currency' => $currency,
        ]);
    }
}
