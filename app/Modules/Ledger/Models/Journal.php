<?php

namespace App\Modules\Ledger\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Append-only: the database trigger rejects UPDATE/DELETE; these model guards fail earlier with a clear error.
 *
 * @property int $id
 * @property int|null $landlord_id
 * @property string $description
 * @property string|null $reference_type
 * @property int|null $reference_id
 * @property Carbon $posted_at
 * @property-read Collection<int, LedgerEntry> $entries
 */
class Journal extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'landlord_id' => 'integer',
            'reference_id' => 'integer',
            'posted_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Journals are append-only.'));
        static::deleting(fn () => throw new LogicException('Journals are append-only.'));
    }

    /**
     * @return HasMany<LedgerEntry, $this>
     */
    public function entries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class);
    }
}
