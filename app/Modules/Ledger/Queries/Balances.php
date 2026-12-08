<?php

namespace App\Modules\Ledger\Queries;

use App\Modules\Ledger\Enums\AccountKind;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Models\LedgerEntry;
use App\Support\Money;

final class Balances
{
    /**
     * Debits minus credits. Positive on a receivable means the tenant owes; negative on a payable means
     * the landlord is owed.
     */
    public function of(LedgerAccount $account): Money
    {
        $balance = LedgerEntry::query()
            ->where('ledger_account_id', $account->id)
            ->selectRaw("coalesce(sum(case when direction = 'debit' then amount else -amount end), 0) as balance")
            ->value('balance');

        return Money::of((int) $balance, $account->currency);
    }

    public function ofOwner(string $ownerType, int $ownerId, AccountKind $kind, string $currency): Money
    {
        $account = LedgerAccount::query()
            ->where('owner_type', $ownerType)
            ->where('owner_id', $ownerId)
            ->where('kind', $kind->value)
            ->where('currency', $currency)
            ->first();

        return $account === null ? Money::zero($currency) : $this->of($account);
    }
}
