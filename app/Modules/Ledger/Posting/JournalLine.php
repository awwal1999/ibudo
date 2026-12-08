<?php

namespace App\Modules\Ledger\Posting;

use App\Modules\Ledger\Enums\EntryDirection;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Support\Money;

final readonly class JournalLine
{
    public function __construct(
        public LedgerAccount $account,
        public EntryDirection $direction,
        public Money $amount,
    ) {}

    public static function debit(LedgerAccount $account, Money $amount): self
    {
        return new self($account, EntryDirection::Debit, $amount);
    }

    public static function credit(LedgerAccount $account, Money $amount): self
    {
        return new self($account, EntryDirection::Credit, $amount);
    }
}
