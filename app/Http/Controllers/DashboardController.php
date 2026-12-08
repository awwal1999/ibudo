<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Modules\Identity\Enums\Role;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Queries\CollectionsOverview;
use App\Modules\Portfolio\Access\LandlordAccess;
use App\Modules\Portfolio\Access\LandlordContext;
use App\Modules\Tenancy\Queries\LandlordOverview;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __invoke(
        Request $request,
        LandlordContext $context,
        LandlordAccess $access,
        LandlordOverview $overview,
        CollectionsOverview $collections,
    ): Response|RedirectResponse {
        $user = $request->user();
        $role = $user instanceof User ? $user->activeRole() : null;

        if ($role === Role::Tenant) {
            return to_route('tenant.homes');
        }

        if ($user instanceof User && ($role === Role::Landlord || $role === Role::Manager)) {
            if ($context->resolve($request) === null) {
                return to_route('landlord-context.edit');
            }

            $scope = $access->forUserOrFail($user);

            return Inertia::render('landlord/dashboard', [
                'overview' => $overview->for($scope),
                // Money figures name tenants: same rule as the payments list (tenants.view + payments.view).
                'collections' => Gate::allows('viewAny', Payment::class) ? $collections->for($scope) : null,
            ]);
        }

        return Inertia::render('dashboard');
    }
}
