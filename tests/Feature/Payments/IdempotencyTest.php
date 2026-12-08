<?php

namespace Tests\Feature\Payments;

use App\Modules\Payments\Actions\RecordOfflinePayment;
use App\Modules\Payments\Models\Payment;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Enums\LeasePeriod;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\CreatesLandlords;
use Tests\TestCase;

class IdempotencyTest extends TestCase
{
    use CreatesLandlords, RefreshDatabase;

    private const KEY = '1c9f3a52-7e4b-4f0a-8d6e-3a2b1c0d9e8f';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-01-15 10:00:00', 'Africa/Lagos'));
    }

    private function lease(): Lease
    {
        $landlord = $this->createLandlord();
        $unit = Unit::factory()->for(Property::factory()->for($landlord))->create();

        return Lease::factory()->for($unit)->for(Tenant::factory()->for($landlord))->create([
            'period' => LeasePeriod::Monthly,
            'rent' => Money::of(10_000_000, 'NGN'),
        ]);
    }

    private function record(Lease $lease, ?string $key): Payment
    {
        return app(RecordOfflinePayment::class)->handle(
            $lease, Money::of(1000, 'NGN'), CarbonImmutable::parse('2027-01-15'), null, null, $lease->tenant->landlord->owner, $key,
        );
    }

    public function test_a_retry_after_the_lease_was_cancelled_returns_the_existing_payment(): void
    {
        $lease = $this->lease();
        $first = $this->record($lease, self::KEY);

        $lease->forceFill(['terminated_on' => $lease->starts_on->subDay()])->save();
        $this->assertTrue($lease->refresh()->isCancelled());

        $second = $this->record($lease, self::KEY);

        $this->assertFalse($second->wasRecentlyCreated);
        $this->assertSame($first->id, $second->id);
    }

    public function test_a_new_payment_on_a_cancelled_lease_is_still_refused(): void
    {
        $lease = $this->lease();
        $lease->forceFill(['terminated_on' => $lease->starts_on->subDay()])->save();

        $this->expectException(\LogicException::class);
        $this->record($lease, self::KEY);
    }

    public function test_a_unique_violation_that_is_not_the_key_is_rethrown(): void
    {
        $lease = $this->lease();
        Payment::creating(function (): void {
            throw new UniqueConstraintViolationException('pgsql', 'insert into payments', [], new \Exception('some other unique index'));
        });

        $this->expectException(UniqueConstraintViolationException::class);
        $this->record($lease, self::KEY);
    }
}
