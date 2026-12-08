<?php

namespace App\Modules\Portfolio\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Portfolio\Access\ManagerAudit;
use App\Modules\Portfolio\Contracts\UnitOccupancy;
use App\Modules\Portfolio\Http\Requests\UnitRequest;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class UnitController extends Controller
{
    public function __construct(
        private readonly ManagerAudit $audit,
        private readonly UnitOccupancy $occupancy,
    ) {}

    public function store(UnitRequest $request, Property $property): RedirectResponse
    {
        Gate::authorize('update', $property);

        $unit = new Unit($request->validated());
        $unit->landlord_id = $property->landlord_id;
        $unit->property_id = $property->id;
        $unit->save();

        /** @var User $user */
        $user = $request->user();
        $this->audit->record($user, 'unit.created', $unit, after: ['label' => $unit->label, 'property_id' => $unit->property_id]);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Unit added.']);

        return to_route('properties.show', $property);
    }

    public function edit(Unit $unit): Response
    {
        Gate::authorize('update', $unit);

        return Inertia::render('units/edit', [
            'unit' => ['id' => $unit->id, 'label' => $unit->label],
            'property' => ['id' => $unit->property->id, 'name' => $unit->property->name],
            'can' => ['delete' => Gate::allows('delete', $unit)],
        ]);
    }

    public function update(UnitRequest $request, Unit $unit): RedirectResponse
    {
        Gate::authorize('update', $unit);

        $before = ['label' => $unit->label];
        $unit->update($request->validated());

        /** @var User $user */
        $user = $request->user();
        $this->audit->record($user, 'unit.updated', $unit, $before, ['label' => $unit->label]);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Unit updated.']);

        return to_route('properties.show', $unit->property_id);
    }

    public function destroy(Unit $unit): RedirectResponse
    {
        Gate::authorize('delete', $unit);

        if ($this->occupancy->hasLeaseHistory($unit->id)) {
            return back()->withErrors(['unit' => 'This unit has lease history and cannot be deleted.']);
        }

        $propertyId = $unit->property_id;
        try {
            $unit->delete();
        } catch (Throwable $e) {
            if (! $e instanceof QueryException || $e->getCode() !== '23503') {
                throw $e;
            }

            return back()->withErrors(['unit' => 'This unit has lease history and cannot be deleted.']);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Unit deleted.']);

        return to_route('properties.show', $propertyId);
    }
}
