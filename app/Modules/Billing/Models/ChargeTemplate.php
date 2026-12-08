<?php

namespace App\Modules\Billing\Models;

use App\Modules\Tenancy\Models\Lease;
use App\Support\Casts\MoneyCast;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A recurring due billed once per lease period on the rent invoice. Rent itself always comes from the lease.
 *
 * @property int $id
 * @property int $landlord_id
 * @property int $lease_id
 * @property string $name
 * @property Money $amount
 * @property bool $active
 * @property-read Lease $lease
 */
class ChargeTemplate extends Model
{
    protected $fillable = ['name', 'amount', 'active'];

    protected function casts(): array
    {
        return [
            'amount' => MoneyCast::class.':amount,currency',
            'active' => 'boolean',
        ];
    }

    public static function newFor(Lease $lease, string $name, Money $amount): self
    {
        $template = new self(['name' => $name, 'amount' => $amount, 'active' => true]);
        $template->forceFill(['landlord_id' => $lease->landlord_id, 'lease_id' => $lease->id])->save();

        return $template;
    }

    /**
     * @return BelongsTo<Lease, $this>
     */
    public function lease(): BelongsTo
    {
        return $this->belongsTo(Lease::class);
    }
}
