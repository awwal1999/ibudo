<?php

namespace Tests\Feature\Portfolio;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\CreatesLandlords;
use Tests\Concerns\CreatesManagers;
use Tests\TestCase;

class ManagerPagesTest extends TestCase
{
    use CreatesLandlords, CreatesManagers, RefreshDatabase;

    public function test_manager_pages_render(): void
    {
        $landlord = $this->createLandlord();
        $assignment = $this->createManager($landlord);
        $owner = $landlord->owner;

        $this->actingAs($owner)->get(route('managers.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->component('managers/index'));
        $this->actingAs($owner)->get(route('managers.create'))
            ->assertInertia(fn (AssertableInertia $page) => $page->component('managers/create'));
        $this->actingAs($owner)->get(route('managers.edit', $assignment))
            ->assertInertia(fn (AssertableInertia $page) => $page->component('managers/edit'));
    }
}
