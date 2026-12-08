<?php

namespace Database\Factories;

use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Enums\LeasePeriod;
use App\Modules\Tenancy\Enums\LeaseStatus;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\Money;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Lease>
 */
class LeaseFactory extends Factory
{
    protected $model = Lease::class;

    public function definition(): array
    {
        return [
            'unit_id' => Unit::factory(),
            'landlord_id' => fn (array $attributes) => Unit::query()->whereKey($attributes['unit_id'])->firstOrFail()->landlord_id,
            'tenant_id' => fn (array $attributes) => Tenant::factory()->create(['landlord_id' => $attributes['landlord_id']])->id,
            'starts_on' => '2027-01-01',
            'billing_starts_on' => fn (array $attributes) => $attributes['starts_on'],
            'ends_on' => '2027-12-31',
            'rent' => Money::of(120000000, 'NGN'),
            'period' => LeasePeriod::Annual,
            'status' => LeaseStatus::Active,
        ];
    }
}
