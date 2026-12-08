<?php

namespace Tests\Feature\Payments;

use App\Models\User;
use App\Modules\Admin\Models\AuditLog;
use App\Modules\Identity\Enums\Role;
use App\Modules\Payments\Actions\RecordOfflinePayment;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Portfolio\Enums\ManagerScope;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Models\Lease;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesLandlords;
use Tests\Concerns\CreatesManagers;
use Tests\TestCase;

class PaymentHttpTest extends TestCase
{
    use CreatesLandlords, CreatesManagers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-01-15 10:00:00', 'Africa/Lagos'));
        Storage::fake('local');
    }

    private function lease(?Property $property = null): Lease
    {
        $property ??= Property::factory()->for($this->createLandlord())->create();

        return Lease::factory()->for(Unit::factory()->for($property))->create();
    }

    private function payment(Lease $lease, ?UploadedFile $proof = null): Payment
    {
        return app(RecordOfflinePayment::class)->handle($lease, Money::of(1000, 'NGN'), CarbonImmutable::parse('2027-01-10'), null, $proof, $lease->tenant->landlord->owner);
    }

    public function test_owner_records_a_payment_with_proof(): void
    {
        $lease = $this->lease();
        $owner = $lease->tenant->landlord->owner;

        $this->actingAs($owner)->post(route('payments.store', $lease), [
            'amount' => '50,000',
            'paid_on' => '2027-01-14',
            'note' => 'Bank transfer',
            'proof' => UploadedFile::fake()->create('receipt.pdf', 100, 'application/pdf'),
            'idempotency_key' => (string) Str::uuid(),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $payment = Payment::query()->firstOrFail();
        $this->assertSame(5_000_000, $payment->amount->amount);
        $this->assertSame('2027-01-14', $payment->paid_on->toDateString());
        $this->assertSame('Bank transfer', $payment->note);
        $this->assertSame($owner->id, $payment->recorded_by_user_id);
        $this->assertNotNull($payment->proof_path);
        Storage::disk('local')->assertExists($payment->proof_path);
        $log = AuditLog::query()->where('action', 'payment.recorded')->firstOrFail();
        $this->assertSame($lease->landlord_id, $log->landlord_id);
        $this->assertSame(5_000_000, $log->after['amount'] ?? null);
    }

    public function test_validation(): void
    {
        $lease = $this->lease();
        $owner = $lease->tenant->landlord->owner;

        $this->actingAs($owner)->post(route('payments.store', $lease), ['amount' => '1,000', 'paid_on' => '2027-01-16'])
            ->assertSessionHasErrors(['paid_on' => 'The payment date cannot be in the future.']);
        $this->actingAs($owner)->post(route('payments.store', $lease), ['amount' => '1000000000000', 'paid_on' => '2027-01-15'])
            ->assertSessionHasErrors(['amount' => 'Amount cannot be more than ₦999,999,999,999.99.']);
        $this->actingAs($owner)->post(route('payments.store', $lease), [
            'amount' => '1', 'paid_on' => '2027-01-15', 'proof' => UploadedFile::fake()->create('notes.txt', 1, 'text/plain'),
        ])->assertSessionHasErrors(['proof' => 'Upload a JPG, PNG or PDF.']);
        $this->actingAs($owner)->post(route('payments.store', $lease), [
            'amount' => '1', 'paid_on' => '2027-01-15', 'proof' => UploadedFile::fake()->create('big.pdf', 6000, 'application/pdf'),
        ])->assertSessionHasErrors(['proof' => 'The proof file must be 5 MB or smaller.']);

        $this->assertSame(0, Payment::count());
    }

    public function test_reversal_needs_a_reason_and_happens_once(): void
    {
        $lease = $this->lease();
        $owner = $lease->tenant->landlord->owner;
        $payment = $this->payment($lease);

        $this->actingAs($owner)->post(route('payments.reverse', $payment), ['reason' => ''])
            ->assertSessionHasErrors(['reason' => 'Say why this payment is being reversed.']);
        $this->actingAs($owner)->post(route('payments.reverse', $payment), ['reason' => 'Recorded twice'])
            ->assertSessionHasNoErrors();
        $this->actingAs($owner)->post(route('payments.reverse', $payment), ['reason' => 'Again'])
            ->assertSessionHasErrors(['payment' => 'This payment has already been reversed.']);

        $this->assertSame(PaymentStatus::Reversed, $payment->fresh()?->status);
        $log = AuditLog::query()->where('action', 'payment.reversed')->firstOrFail();
        $this->assertSame('Recorded twice', $log->after['reason'] ?? null);
    }

    public function test_double_submit_with_the_same_key_records_one_payment(): void
    {
        $lease = $this->lease();
        $owner = $lease->tenant->landlord->owner;
        $payload = ['amount' => '1,000', 'paid_on' => '2027-01-15', 'idempotency_key' => (string) Str::uuid()];

        $this->actingAs($owner)->post(route('payments.store', $lease), $payload)->assertSessionHasNoErrors();
        $this->actingAs($owner)->post(route('payments.store', $lease), $payload)->assertSessionHasNoErrors();
        $this->actingAs($owner)->post(route('payments.store', $lease), ['amount' => '1,000', 'paid_on' => '2027-01-15'])
            ->assertSessionHasErrors('idempotency_key');

        $this->assertSame(1, Payment::count());
        $this->assertSame(1, AuditLog::query()->where('action', 'payment.recorded')->count());

        $other = $this->lease(Property::factory()->for($lease->tenant->landlord)->create());
        $this->actingAs($owner)->post(route('payments.store', $other), $payload)
            ->assertSessionHasErrors(['idempotency_key' => 'This form was already used for another lease. Reload the page and try again.']);
        $this->assertSame(1, Payment::count());
    }

    public function test_proof_download_is_authorized(): void
    {
        $landlord = $this->createLandlord();
        $propertyA = Property::factory()->for($landlord)->create();
        $lease = $this->lease($propertyA);
        $withProof = $this->payment($lease, UploadedFile::fake()->create('receipt.pdf', 10, 'application/pdf'));
        $withoutProof = $this->payment($lease);
        $viewer = $this->createManager($landlord, ManagerScope::Selected, [LandlordPermission::TenantsView, LandlordPermission::PaymentsView], [$propertyA])->manager;
        $recorderOnly = $this->createManager($landlord, ManagerScope::All, [LandlordPermission::TenantsView, LandlordPermission::PaymentsRecordOffline])->manager;
        $stranger = $this->createLandlord()->owner;

        $this->actingAs($landlord->owner)->get(route('payments.proof', $withProof))
            ->assertOk()->assertDownload("payment-{$withProof->id}-proof.pdf")
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->actingAs($viewer)->get(route('payments.proof', $withProof))->assertOk();
        $this->actingAs($recorderOnly)->get(route('payments.proof', $withProof))->assertForbidden();
        $this->actingAs($stranger)->get(route('payments.proof', $withProof))->assertForbidden();
        $this->actingAs($landlord->owner)->get(route('payments.proof', $withoutProof))->assertNotFound();
    }

    public function test_managers_need_record_permission_and_scope_before_validation(): void
    {
        $landlord = $this->createLandlord();
        $propertyA = Property::factory()->for($landlord)->create();
        $leaseA = $this->lease($propertyA);
        $leaseB = $this->lease(Property::factory()->for($landlord)->create());
        $viewer = $this->createManager($landlord, ManagerScope::All, [LandlordPermission::TenantsView, LandlordPermission::PaymentsView])->manager;
        $recorder = $this->createManager($landlord, ManagerScope::Selected, [LandlordPermission::TenantsView, LandlordPermission::PaymentsRecordOffline], [$propertyA])->manager;
        $paymentB = $this->payment($leaseB);

        $this->actingAs($viewer)->post(route('payments.store', $leaseA), ['amount' => 'x'])->assertForbidden();
        $this->actingAs($recorder)->post(route('payments.store', $leaseB), ['amount' => 'x'])->assertForbidden();
        $this->actingAs($recorder)->post(route('payments.reverse', $paymentB), ['reason' => ''])->assertForbidden();

        $this->actingAs($recorder)->post(route('payments.store', $leaseA), ['amount' => '2,000', 'paid_on' => '2027-01-15', 'idempotency_key' => (string) Str::uuid()])
            ->assertSessionHasNoErrors();
        $this->assertSame($recorder->id, AuditLog::query()->where('action', 'payment.recorded')->firstOrFail()->actor_user_id);
    }

    /**
     * Cancel the lease in the database once the policy has allowed the write, so only the action's lock sees it.
     */
    private function cancelAfterAuthorization(Lease $lease): void
    {
        Gate::after(function () use ($lease): void {
            Lease::query()->whereKey($lease->id)->update(['terminated_on' => $lease->starts_on->subDay()->toDateString()]);
        });
    }

    public function test_a_lease_cancelled_after_authorization_is_a_form_error(): void
    {
        $lease = $this->lease();
        $this->cancelAfterAuthorization($lease);

        $this->actingAs($lease->tenant->landlord->owner)->post(route('payments.store', $lease), [
            'amount' => '1,000', 'paid_on' => '2027-01-15', 'idempotency_key' => (string) Str::uuid(),
        ])->assertRedirect()->assertSessionHasErrors(['lease' => 'This lease was cancelled.']);

        $this->assertSame(0, Payment::count());
        $this->assertSame(0, AuditLog::query()->where('action', 'payment.recorded')->count());
    }

    public function test_a_non_numeric_id_is_not_found(): void
    {
        $owner = $this->createLandlord()->owner;

        $this->actingAs($owner)->post('/payments/abc/reverse', ['reason' => 'x'])->assertNotFound();
        $this->actingAs($owner)->get('/payments/abc/proof')->assertNotFound();
        $this->actingAs($owner)->post('/leases/abc/payments', ['amount' => '1'])->assertNotFound();
    }

    public function test_the_leases_tenant_cannot_download_proof(): void
    {
        $lease = $this->lease();
        $payment = $this->payment($lease, UploadedFile::fake()->create('receipt.pdf', 10, 'application/pdf'));
        $user = User::factory()->create();
        $user->assignRole(Role::Tenant->value);
        $user->switchRole(Role::Tenant);
        $lease->tenant->forceFill(['user_id' => $user->id])->save();

        $response = $this->actingAs($user)->get(route('payments.proof', $payment));

        $this->assertNull($response->headers->get('Content-Disposition'));
        $response->assertForbidden();
    }

    public function test_another_landlords_owner_cannot_record_or_reverse(): void
    {
        $lease = $this->lease();
        $payment = $this->payment($lease);
        $stranger = $this->createLandlord()->owner;

        $this->actingAs($stranger)->post(route('payments.store', $lease), [
            'amount' => '1,000', 'paid_on' => '2027-01-15', 'idempotency_key' => (string) Str::uuid(),
        ])->assertForbidden();
        $this->actingAs($stranger)->post(route('payments.reverse', $payment), ['reason' => 'Mine'])->assertForbidden();

        $this->assertSame(1, Payment::count());
        $this->assertSame(PaymentStatus::Succeeded, $payment->fresh()?->status);
    }
}
