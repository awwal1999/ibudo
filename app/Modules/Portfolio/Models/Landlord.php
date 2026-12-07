<?php

namespace App\Modules\Portfolio\Models;

use App\Models\User;
use Database\Factories\LandlordFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $owner_user_id
 * @property string $display_name
 * @property string $country
 * @property string $currency
 * @property string $kyc_status
 * @property bool $payouts_enabled
 * @property int|null $fee_plan_id
 * @property int $invoice_lead_days
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User $owner
 */
class Landlord extends Model
{
    /** @use HasFactory<LandlordFactory> */
    use HasFactory;

    /**
     * Mirror the database defaults so freshly created models are complete in memory.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'country' => 'NG',
        'currency' => 'NGN',
        'kyc_status' => 'unverified',
        'payouts_enabled' => false,
        'invoice_lead_days' => 30,
    ];

    protected $fillable = ['owner_user_id', 'display_name', 'country', 'currency', 'invoice_lead_days'];

    protected function casts(): array
    {
        return [
            'payouts_enabled' => 'boolean',
            'invoice_lead_days' => 'integer',
        ];
    }

    protected static function newFactory(): LandlordFactory
    {
        return LandlordFactory::new();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    /**
     * @return HasMany<Property, $this>
     */
    public function properties(): HasMany
    {
        return $this->hasMany(Property::class);
    }
}
