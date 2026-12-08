<?php

namespace App\Modules\Portfolio\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Portfolio\Access\AccessScope;
use App\Modules\Portfolio\Access\CurrentLandlord;
use App\Modules\Portfolio\Access\LandlordAccess;
use App\Modules\Portfolio\Access\ManagerAudit;
use App\Modules\Portfolio\Contracts\UnitOccupancy;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Portfolio\Enums\PropertyType;
use App\Modules\Portfolio\Http\Requests\PropertyRequest;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class PropertyController extends Controller
{
    public function __construct(
        private readonly CurrentLandlord $current,
        private readonly LandlordAccess $access,
        private readonly ManagerAudit $audit,
        private readonly UnitOccupancy $occupancy,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Property::class);

        $scope = $this->scope($request);

        $properties = Property::query()
            ->visibleTo($scope)
            ->withCount('units')
            ->orderBy('name')
            ->get()
            ->map(fn (Property $property) => [
                'id' => $property->id,
                'name' => $property->name,
                'address' => $property->address,
                'type_label' => $property->type->label(),
                'units_count' => (int) $property->units_count,
            ]);

        return Inertia::render('properties/index', [
            'properties' => $properties,
            'can' => ['create' => $scope->canCreateProperties()],
        ]);
    }

    public function create(): Response
    {
        Gate::authorize('create', Property::class);

        return Inertia::render('properties/create', ['types' => PropertyType::options()]);
    }

    public function store(PropertyRequest $request): RedirectResponse
    {
        Gate::authorize('create', Property::class);

        $property = new Property($request->validated());
        $property->landlord_id = $this->current->get()->id;
        $property->save();

        $this->audit->record($this->user($request), 'property.created', $property, after: $this->auditable($property));

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Property added.']);

        return to_route('properties.show', $property);
    }

    public function show(Request $request, Property $property): Response
    {
        Gate::authorize('view', $property);

        $scope = $this->scope($request);
        $units = Unit::query()->visibleTo($scope)->where('property_id', $property->id)->orderBy('label')->get();
        $unitIds = $units->map(fn (Unit $unit) => $unit->id)->all();
        $occupants = $this->occupancy->occupants($unitIds);
        $leaseIds = $this->occupancy->activeLeaseIds($unitIds);
        $seesTenants = $scope->grants(LandlordPermission::TenantsView);
        $canManage = $scope->canManageProperty($property->landlord_id, $property->id);

        return Inertia::render('properties/show', [
            'property' => $this->detail($property),
            'units' => $units->map(fn (Unit $unit) => [
                'id' => $unit->id,
                'label' => $unit->label,
                'occupied' => array_key_exists($unit->id, $occupants),
                'tenant_name' => $seesTenants ? ($occupants[$unit->id] ?? null) : null,
                'lease_id' => $seesTenants ? ($leaseIds[$unit->id] ?? null) : null,
            ]),
            'can' => [
                'update' => $canManage,
                'manage_units' => $canManage,
                'create_lease' => $seesTenants && $scope->grants(LandlordPermission::LeasesManage),
            ],
        ]);
    }

    public function edit(Property $property): Response
    {
        Gate::authorize('update', $property);

        return Inertia::render('properties/edit', [
            'property' => $this->detail($property),
            'types' => PropertyType::options(),
            'can' => ['delete' => Gate::allows('delete', $property)],
        ]);
    }

    public function update(PropertyRequest $request, Property $property): RedirectResponse
    {
        Gate::authorize('update', $property);

        $before = $this->auditable($property);
        $property->update($request->validated());

        $this->audit->record($this->user($request), 'property.updated', $property, $before, $this->auditable($property));

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Property updated.']);

        return to_route('properties.show', $property);
    }

    public function destroy(Property $property): RedirectResponse
    {
        Gate::authorize('delete', $property);

        if ($property->units()->exists()) {
            return back()->withErrors(['property' => 'Remove all units before deleting this property.']);
        }

        try {
            $property->delete();
        } catch (Throwable $e) {
            if (! $e instanceof QueryException || $e->getCode() !== '23503') {
                throw $e;
            }

            return back()->withErrors(['property' => 'Remove all units before deleting this property.']);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Property deleted.']);

        return to_route('properties.index');
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }

    private function scope(Request $request): AccessScope
    {
        return $this->access->forUserOrFail($this->user($request));
    }

    /**
     * @return array{id: int, name: string, address: string, type: string, type_label: string}
     */
    private function detail(Property $property): array
    {
        return [
            'id' => $property->id,
            'name' => $property->name,
            'address' => $property->address,
            'type' => $property->type->value,
            'type_label' => $property->type->label(),
        ];
    }

    /**
     * @return array{name: string, address: string, type: string}
     */
    private function auditable(Property $property): array
    {
        return ['name' => $property->name, 'address' => $property->address, 'type' => $property->type->value];
    }
}
