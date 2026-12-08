<?php

namespace Tests\Feature\Billing;

use App\Modules\Admin\Models\AuditLog;
use App\Modules\Billing\Models\ChargeTemplate;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Portfolio\Enums\ManagerScope;
use App\Modules\Portfolio\Models\Landlord;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Models\Lease;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesLandlords;
use Tests\Concerns\CreatesManagers;
use Tests\TestCase;

class ChargeTemplateHttpTest extends TestCase
{
    use CreatesLandlords, CreatesManagers, RefreshDatabase;

    /**
     * @return array{Landlord, Property, Lease, Lease}
     */
    private function portfolio(): array
    {
        $landlord = $this->createLandlord();
        $propertyA = Property::factory()->for($landlord)->create();
        $leaseA = Lease::factory()->for(Unit::factory()->for($propertyA))->create();
        $leaseB = Lease::factory()->for(Unit::factory()->for(Property::factory()->for($landlord)))->create();

        return [$landlord, $propertyA, $leaseA, $leaseB];
    }

    public function test_owner_adds_updates_and_removes_dues(): void
    {
        [$landlord, , $lease] = $this->portfolio();
        $owner = $landlord->owner;

        $this->actingAs($owner)->post(route('charge-templates.store', $lease), ['name' => 'Service charge', 'amount' => '5,000'])
            ->assertRedirect()->assertSessionHasNoErrors();

        $template = ChargeTemplate::query()->firstOrFail();
        $this->assertSame(500000, $template->amount->amount);
        $this->assertSame($lease->landlord_id, $template->landlord_id);
        $this->assertTrue($template->active);
        $log = AuditLog::query()->where('action', 'charge_template.created')->firstOrFail();
        $this->assertSame($owner->id, $log->actor_user_id);
        $this->assertSame($landlord->id, $log->landlord_id);

        $this->actingAs($owner)->put(route('charge-templates.update', $template), ['name' => 'Estate dues', 'amount' => '6,000', 'active' => '0'])
            ->assertSessionHasNoErrors();
        $template->refresh();
        $this->assertSame('Estate dues', $template->name);
        $this->assertSame(600000, $template->amount->amount);
        $this->assertFalse($template->active);
        $updated = AuditLog::query()->where('action', 'charge_template.updated')->firstOrFail();
        $this->assertSame(500000, $updated->before['amount']);
        $this->assertSame(600000, $updated->after['amount']);

        $this->actingAs($owner)->delete(route('charge-templates.destroy', $template))->assertSessionHasNoErrors();
        $this->assertModelMissing($template);
        $this->assertTrue(AuditLog::query()->where('action', 'charge_template.deleted')->exists());
    }

    public function test_validation(): void
    {
        [$landlord, , $lease] = $this->portfolio();

        $this->actingAs($landlord->owner)->post(route('charge-templates.store', $lease), ['name' => '', 'amount' => '1,000,000,000,000'])
            ->assertSessionHasErrors(['name', 'amount' => 'Amount cannot be more than ₦999,999,999,999.99.']);
        $this->actingAs($landlord->owner)->post(route('charge-templates.store', $lease), ['name' => 'X', 'amount' => '0'])
            ->assertSessionHasErrors(['amount' => 'Amount must be more than zero.']);
        $this->assertSame(0, ChargeTemplate::count());
    }

    public function test_managers_need_permission_and_scope_before_validation(): void
    {
        [$landlord, $propertyA, $leaseA, $leaseB] = $this->portfolio();
        $viewer = $this->createManager($landlord, ManagerScope::All, [LandlordPermission::TenantsView])->manager;
        $charges = $this->createManager($landlord, ManagerScope::Selected, [LandlordPermission::TenantsView, LandlordPermission::ChargesManage], [$propertyA])->manager;
        $templateB = ChargeTemplate::newFor($leaseB, 'Service', Money::of(100, 'NGN'));

        $this->actingAs($viewer)->post(route('charge-templates.store', $leaseA), ['amount' => 'x'])->assertForbidden();
        $this->actingAs($charges)->post(route('charge-templates.store', $leaseB), ['amount' => 'x'])->assertForbidden();
        $this->actingAs($charges)->put(route('charge-templates.update', $templateB), ['name' => 'Y', 'amount' => '1'])->assertForbidden();
        $this->actingAs($charges)->delete(route('charge-templates.destroy', $templateB))->assertForbidden();

        $this->actingAs($charges)->post(route('charge-templates.store', $leaseA), ['name' => 'Water', 'amount' => '1,500'])
            ->assertSessionHasNoErrors();

        $log = AuditLog::query()->where('action', 'charge_template.created')->firstOrFail();
        $this->assertSame($charges->id, $log->actor_user_id);
        $this->assertSame($landlord->id, $log->landlord_id);
    }

    public function test_another_landlords_owner_is_forbidden(): void
    {
        [, , $lease] = $this->portfolio();
        $template = ChargeTemplate::newFor($lease, 'Service', Money::of(100, 'NGN'));
        $stranger = $this->createLandlord()->owner;

        $this->actingAs($stranger)->post(route('charge-templates.store', $lease), ['name' => 'X', 'amount' => '1'])->assertForbidden();
        $this->actingAs($stranger)->put(route('charge-templates.update', $template), ['name' => 'X', 'amount' => '1'])->assertForbidden();
        $this->actingAs($stranger)->delete(route('charge-templates.destroy', $template))->assertForbidden();

        $this->assertModelExists($template);
        $this->assertSame(0, AuditLog::query()->where('action', 'like', 'charge_template.%')->count());
    }

    public function test_a_non_numeric_id_is_not_found(): void
    {
        $owner = $this->createLandlord()->owner;

        $this->actingAs($owner)->put('/charge-templates/abc', ['name' => 'X', 'amount' => '1'])->assertNotFound();
        $this->actingAs($owner)->delete('/charge-templates/abc')->assertNotFound();
        $this->actingAs($owner)->post('/invoices/abc/void')->assertNotFound();
    }
}
