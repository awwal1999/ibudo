<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Modules\Identity\Enums\Role;
use App\Modules\Portfolio\Access\LandlordAccess;
use App\Modules\Portfolio\Access\LandlordContext;
use App\Modules\Tenancy\Queries\LandlordOverview;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __invoke(
        Request $request,
        LandlordContext $context,
        LandlordAccess $access,
        LandlordOverview $overview,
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

            return Inertia::render('landlord/dashboard', [
                'overview' => $overview->for($access->forUserOrFail($user)),
            ]);
        }

        return Inertia::render('dashboard');
    }
}
