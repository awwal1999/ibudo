<?php

namespace Tests\Feature\Tenancy;

use App\Models\User;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\CreatesLandlords;
use Tests\TestCase;

class TenantTest extends TestCase
{
    use CreatesLandlords, RefreshDatabase;

    public function test_landlord_can_add_offline_tenant_with_local_phone(): void
    {
        $landlord = $this->createLandlord();

        $this->actingAs($landlord->owner)->post(route('tenants.store'), [
            'name' => 'Chinedu Okafor',
            'phone' => '0803 123 4567',
            'email' => 'Chinedu@Example.com',
        ])->assertRedirect();

        $tenant = Tenant::firstOrFail();
        $this->assertSame('+2348031234567', $tenant->phone);
        $this->assertSame('chinedu@example.com', $tenant->email);
        $this->assertSame($landlord->id, $tenant->landlord_id);
        $this->assertTrue($tenant->isOffline());
    }

    public function test_phone_unique_per_landlord_but_not_across_landlords(): void
    {
        $landlord = $this->createLandlord();
        Tenant::factory()->for($landlord)->create(['phone' => '+2348031234567']);
        Tenant::factory()->create(['phone' => '+2348039999999']);

        $this->actingAs($landlord->owner)->post(route('tenants.store'), [
            'name' => 'Dup', 'phone' => '08031234567',
        ])->assertSessionHasErrors('phone');

        $this->actingAs($landlord->owner)->post(route('tenants.store'), [
            'name' => 'Shared', 'phone' => '08039999999',
        ])->assertSessionHasNoErrors();
    }

    public function test_invalid_phone_and_array_input_are_rejected(): void
    {
        $landlord = $this->createLandlord();

        $this->actingAs($landlord->owner)->post(route('tenants.store'), ['name' => 'X', 'phone' => '12345'])
            ->assertSessionHasErrors('phone');
        $this->actingAs($landlord->owner)->post(route('tenants.store'), ['name' => 'X', 'phone' => ['x']])
            ->assertSessionHasErrors('phone');
    }

    public function test_index_lists_only_own_tenants(): void
    {
        $landlord = $this->createLandlord();
        Tenant::factory()->for($landlord)->create(['name' => 'Mine']);
        Tenant::factory()->for($landlord)->create(['name' => 'Linked', 'user_id' => User::factory()]);
        Tenant::factory()->create(['name' => 'Theirs']);

        $this->actingAs($landlord->owner)->get(route('tenants.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('tenants/index')
                ->has('tenants', 2)
                ->where('tenants.0.name', 'Linked')
                ->where('tenants.0.has_account', true)
                ->where('tenants.1.name', 'Mine')
                ->where('tenants.1.has_account', false));
    }

    public function test_landlord_can_update_and_delete_tenant(): void
    {
        $landlord = $this->createLandlord();
        $tenant = Tenant::factory()->for($landlord)->create();

        $this->actingAs($landlord->owner)->put(route('tenants.update', $tenant), [
            'name' => 'New Name', 'phone' => $tenant->phone,
        ])->assertRedirect(route('tenants.show', $tenant));
        $this->assertSame('New Name', $tenant->fresh()->name);

        $this->actingAs($landlord->owner)->delete(route('tenants.destroy', $tenant))
            ->assertRedirect(route('tenants.index'));
        $this->assertModelMissing($tenant);
    }

    public function test_other_landlords_tenants_are_forbidden(): void
    {
        $landlord = $this->createLandlord();
        $foreign = Tenant::factory()->create();
        $owner = $landlord->owner;

        $this->actingAs($owner)->get(route('tenants.show', $foreign))->assertForbidden();
        $this->actingAs($owner)->get(route('tenants.edit', $foreign))->assertForbidden();
        $this->actingAs($owner)->put(route('tenants.update', $foreign), ['name' => 'x', 'phone' => '08030000000'])->assertForbidden();
        $this->actingAs($owner)->put(route('tenants.update', $foreign), ['name' => '', 'phone' => 'bad'])->assertForbidden();
        $this->actingAs($owner)->delete(route('tenants.destroy', $foreign))->assertForbidden();
    }

    public function test_update_rejects_phone_of_sibling_tenant(): void
    {
        $landlord = $this->createLandlord();
        Tenant::factory()->for($landlord)->create(['phone' => '+2348031111111']);
        $tenant = Tenant::factory()->for($landlord)->create(['phone' => '+2348032222222']);

        $this->actingAs($landlord->owner)->put(route('tenants.update', $tenant), [
            'name' => $tenant->name,
            'phone' => '0803 111 1111',
        ])->assertSessionHasErrors('phone');

        $this->assertSame('+2348032222222', $tenant->fresh()?->phone);
    }

    public function test_invalid_email_is_rejected(): void
    {
        $landlord = $this->createLandlord();

        $this->actingAs($landlord->owner)->post(route('tenants.store'), [
            'name' => 'Chinedu', 'phone' => '0803 123 4567', 'email' => 'not-an-email',
        ])->assertSessionHasErrors('email');

        $this->assertDatabaseCount('tenants', 0);
    }
}
