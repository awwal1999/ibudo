<?php

namespace App\Modules\Ledger\Models;

use App\Modules\Ledger\Enums\AccountKind;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $owner_type
 * @property int $owner_id
 * @property AccountKind $kind
 * @property string $currency
 */
class LedgerAccount extends Model
{
    protected $fillable = ['owner_type', 'owner_id', 'kind', 'currency'];

    protected function casts(): array
    {
        return [
            'owner_id' => 'integer',
            'kind' => AccountKind::class,
        ];
    }

    /**
     * @return HasMany<LedgerEntry, $this>
     */
    public function entries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class);
    }
}
