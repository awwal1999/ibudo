<?php

namespace App\Modules\Portfolio\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Portfolio\Access\CurrentLandlord;
use App\Modules\Portfolio\Enums\PropertyType;
use App\Modules\Portfolio\Http\Requests\PropertyRequest;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class PropertyController extends Controller
{
    public function __construct(private readonly CurrentLandlord $current) {}

    public function index(): Response
    {
        Gate::authorize('viewAny', Property::class);

        $properties = Property::query()
            ->where('landlord_id', $this->current->get()->id)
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

        return Inertia::render('properties/index', ['properties' => $properties]);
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

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Property added.']);

        return to_route('properties.show', $property);
    }

    public function show(Property $property): Response
    {
        Gate::authorize('view', $property);

        return Inertia::render('properties/show', [
            'property' => $this->detail($property),
            'units' => $property->units()->with('activeLease.tenant')->orderBy('label')->get()->map(fn (Unit $unit) => $this->unitRow($unit)),
        ]);
    }

    public function edit(Property $property): Response
    {
        Gate::authorize('update', $property);

        return Inertia::render('properties/edit', [
            'property' => $this->detail($property),
            'types' => PropertyType::options(),
        ]);
    }

    public function update(PropertyRequest $request, Property $property): RedirectResponse
    {
        Gate::authorize('update', $property);

        $property->update($request->validated());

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
     * @return array{id: int, label: string, occupied: bool, tenant_name: string|null}
     */
    private function unitRow(Unit $unit): array
    {
        return [
            'id' => $unit->id,
            'label' => $unit->label,
            'occupied' => $unit->activeLease !== null,
            'tenant_name' => $unit->activeLease?->tenant->name,
        ];
    }
}
