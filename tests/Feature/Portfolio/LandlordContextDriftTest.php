<?php

namespace Tests\Feature\Portfolio;

use App\Modules\Portfolio\Http\Middleware\ResolveCurrentLandlord;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\PortfolioServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\CreatesLandlords;
use Tests\Concerns\CreatesManagers;
use Tests\TestCase;

class LandlordContextDriftTest extends TestCase
{
    use CreatesLandlords, CreatesManagers, RefreshDatabase;

    private const HEADER = ResolveCurrentLandlord::HEADER;

    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware(PortfolioServiceProvider::LANDLORD_MIDDLEWARE)
            ->post('/_test/write', fn () => response()->json(['ok' => true]));
        Route::middleware(PortfolioServiceProvider::LANDLORD_MIDDLEWARE)
            ->get('/_test/read', fn () => response()->json(['ok' => true]));
    }

    public function test_write_for_a_landlord_no_longer_current_is_refused_with_toast(): void
    {
        $first = $this->createLandlord();
        $second = $this->createLandlord();
        $manager = $this->createManager($first)->manager;
        $this->createManager($second, user: $manager);

        // Tab A loaded while acting for $first; tab B then switched to $second.
        $this->actingAs($manager)->put(route('landlord-context.update'), ['landlord_id' => $second->id]);

        $this->actingAs($manager)
            ->post('/_test/write', [], [self::HEADER => (string) $first->id])
            ->assertRedirect(route('dashboard'))
            ->assertInertiaFlash('toast.type', 'error');
    }

    public function test_matching_header_passes(): void
    {
        $landlord = $this->createLandlord();
        $manager = $this->createManager($landlord)->manager;

        $this->actingAs($manager)
            ->postJson('/_test/write', [], [self::HEADER => (string) $landlord->id])
            ->assertOk();
    }

    public function test_missing_header_passes(): void
    {
        $landlord = $this->createLandlord();
        $manager = $this->createManager($landlord)->manager;

        $this->actingAs($manager)->postJson('/_test/write')->assertOk();
    }

    public function test_reads_ignore_the_header(): void
    {
        $landlord = $this->createLandlord();
        $manager = $this->createManager($landlord)->manager;

        $this->actingAs($manager)->getJson('/_test/read', [self::HEADER => '999999'])->assertOk();
    }

    public function test_garbage_header_is_refused_on_writes(): void
    {
        $landlord = $this->createLandlord();
        $manager = $this->createManager($landlord)->manager;

        $this->actingAs($manager)
            ->post('/_test/write', [], [self::HEADER => 'abc'])
            ->assertRedirect(route('dashboard'));
    }

    public function test_owner_who_switched_to_manager_role_in_another_tab_cannot_write_as_owner(): void
    {
        $owned = $this->createLandlord();
        $owner = $owned->owner;
        $owner->assignRole('landlord');
        $other = $this->createLandlord();
        // Another tab switched this user to their manager role (acting for $other).
        $this->createManager($other, user: $owner);

        $this->actingAs($owner)
            ->post(route('properties.store'), ['name' => 'Drift House', 'address' => '1 Road'], [self::HEADER => (string) $owned->id])
            ->assertRedirect(route('dashboard'));

        $this->assertSame(0, Property::where('name', 'Drift House')->count());
    }
}
