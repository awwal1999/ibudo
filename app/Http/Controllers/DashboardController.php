<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Modules\Identity\Enums\Role;
use App\Modules\Portfolio\Access\CurrentLandlord;
use App\Modules\Portfolio\Access\LandlordResolver;
use App\Modules\Tenancy\Queries\LandlordOverview;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __invoke(
        Request $request,
        LandlordResolver $resolver,
        CurrentLandlord $current,
        LandlordOverview $overview,
    ): Response {
        $user = $request->user();

        if ($user instanceof User && $user->activeRole() === Role::Landlord) {
            $landlord = $resolver->forOwner($user);
            $current->set($landlord);

            return Inertia::render('landlord/dashboard', ['overview' => $overview->for($landlord)]);
        }

        return Inertia::render('dashboard');
    }
}
