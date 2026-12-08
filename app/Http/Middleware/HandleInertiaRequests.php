<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Modules\Identity\Enums\Role;
use App\Modules\Portfolio\Access\CurrentLandlord;
use App\Modules\Portfolio\Access\LandlordAccess;
use App\Modules\Portfolio\Access\LandlordContext;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => [
                'user' => $request->user(),
                'roles' => fn () => $request->user()?->getRoleNames()->values()->all() ?? [],
                'activeRole' => fn () => $request->user()?->activeRole()?->value,
            ],
            'landlord' => function () use ($request) {
                $current = app(CurrentLandlord::class);
                $user = $request->user();
                $route = $request->route();
                $inLandlordContext = $route instanceof Route
                    && (in_array('landlord.context', $route->gatherMiddleware(), true) || $route->getName() === 'dashboard');

                if (! $inLandlordContext || ! $current->isResolved() || ! $user instanceof User) {
                    return null;
                }

                $scope = app(LandlordAccess::class)->forUser($user);

                if ($scope === null) {
                    return null;
                }

                return [
                    'id' => $current->get()->id,
                    'display_name' => $current->get()->display_name,
                    'role' => $scope->owner ? 'owner' : 'manager',
                    'permissions' => $scope->permissionValues(),
                    'accessible' => app(LandlordContext::class)->accessible($user),
                ];
            },
            // Read-only navigation context on every page for landlord/manager roles; never resolves CurrentLandlord.
            'nav' => function () use ($request) {
                $user = $request->user();

                if (! $user instanceof User || ! in_array($user->activeRole(), [Role::Landlord, Role::Manager], true)) {
                    return null;
                }

                $context = app(LandlordContext::class);
                $landlord = $context->peek($request);
                $scope = $landlord === null ? null : app(LandlordAccess::class)->scopeFor($user, $landlord);

                if ($landlord === null || $scope === null) {
                    return null;
                }

                return [
                    'id' => $landlord->id,
                    'display_name' => $landlord->display_name,
                    'role' => $scope->owner ? 'owner' : 'manager',
                    'permissions' => $scope->permissionValues(),
                    'accessible' => $context->accessible($user),
                ];
            },
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
        ];
    }
}
