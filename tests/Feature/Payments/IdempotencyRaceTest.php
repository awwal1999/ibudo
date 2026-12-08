<?php

namespace Tests\Feature\Payments;

use App\Modules\Billing\Actions\CreateOneOffCharge;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Payments\Actions\RecordOfflinePayment;
use App\Modules\Payments\Models\Payment;
use App\Modules\Portfolio\Models\Landlord;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\IdempotencyKeyConflict;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesLandlords;
use Tests\TestCase;

/**
 * The same key posted to two leases at once: both requests pass the in-lock lookup (different lease locks), and
 * the unique index decides. A second connection commits the winner after the lookup, so the loser's INSERT or
 * UPDATE hits a real Postgres unique violation. Committed data is needed for that, so this class truncates
 * instead of wrapping each test in a transaction, and cleans up after itself.
 */
class IdempotencyRaceTest extends TestCase
{
    use CreatesLandlords, DatabaseTruncation;

    private const KEY = '5d0b8c1e-2f3a-4b6c-9d7e-8a1b2c3d4e5f';

    private const RACE_CONNECTION = 'pgsql_race';

    /**
     * Roles are seeded by a migration; every other test relies on them.
     *
     * @var list<string>
     */
    protected array $exceptTables = ['roles'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-01-15 10:00:00', 'Africa/Lagos'));
        config(['database.connections.'.self::RACE_CONNECTION => config('database.connections.pgsql')]);

        $this->beforeApplicationDestroyed(function (): void {
            DB::purge(self::RACE_CONNECTION);
            $this->truncateTablesForAllConnections();
        });
    }

    /**
     * @return array{Lease, Lease}
     */
    private function twoLeases(): array
    {
        $landlord = $this->createLandlord();

        return [$this->leaseFor($landlord), $this->leaseFor($landlord)];
    }

    private function leaseFor(Landlord $landlord): Lease
    {
        return Lease::factory()
            ->for(Unit::factory()->for(Property::factory()->for($landlord)))
            ->for(Tenant::factory()->for($landlord))
            ->create();
    }

    public function test_a_payment_key_won_by_another_lease_in_a_race_is_a_conflict(): void
    {
        [$lease, $other] = $this->twoLeases();

        Payment::creating(function () use ($other): void {
            DB::connection(self::RACE_CONNECTION)->table('payments')->insert([
                'landlord_id' => $other->landlord_id,
                'lease_id' => $other->id,
                'tenant_id' => $other->tenant_id,
                'method' => 'offline',
                'amount' => 1000,
                'currency' => 'NGN',
                'status' => 'succeeded',
                'paid_on' => '2027-01-15',
                'idempotency_key' => self::KEY,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        try {
            app(RecordOfflinePayment::class)->handle(
                $lease, Money::of(1000, 'NGN'), CarbonImmutable::parse('2027-01-15'), null, null, $lease->tenant->landlord->owner, self::KEY,
            );
            $this->fail('Expected an idempotency key conflict.');
        } catch (IdempotencyKeyConflict) {
            // Expected: the INSERT failed on the unique index and the winner belongs to another lease.
        }

        $this->assertSame([$other->id], Payment::query()->pluck('lease_id')->all());
        $this->assertSame(0, DB::table('journals')->count());
    }

    public function test_a_one_off_key_won_by_another_lease_in_a_race_is_a_conflict(): void
    {
        [$lease, $other] = $this->twoLeases();

        Invoice::creating(function () use ($other): void {
            DB::connection(self::RACE_CONNECTION)->table('invoices')->insert([
                'landlord_id' => $other->landlord_id,
                'lease_id' => $other->id,
                'kind' => 'one_off',
                'due_on' => '2027-01-20',
                'status' => 'open',
                'total' => 1000,
                'paid_amount' => 0,
                'currency' => 'NGN',
                'issued_at' => now(),
                'idempotency_key' => self::KEY,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        try {
            app(CreateOneOffCharge::class)->handle($lease, 'Repair', Money::of(1000, 'NGN'), CarbonImmutable::parse('2027-01-20'), self::KEY);
            $this->fail('Expected an idempotency key conflict.');
        } catch (IdempotencyKeyConflict) {
            // Expected: the key write failed on the unique index and the winner belongs to another lease.
        }

        $this->assertSame([$other->id], Invoice::query()->pluck('lease_id')->all());
        $this->assertSame(0, DB::table('journals')->count());
    }
}
