<?php

namespace App\Modules\Portfolio\Access;

use App\Models\User;
use App\Modules\Identity\Enums\Role;
use App\Modules\Portfolio\Models\Landlord;
use App\Modules\Portfolio\Models\ManagerAssignment;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;

/**
 * Resolves the landlord a request acts for. Shared by the landlord.context middleware and the dashboard.
 */
final class LandlordContext
{
    public const SESSION_KEY = 'manager_landlord_id';

    public function __construct(
        private readonly CurrentLandlord $current,
        private readonly LandlordAccess $access,
        private readonly LandlordResolver $resolver,
    ) {}

    /**
     * Owners get their own landlord (created on first use). Managers get the landlord chosen in the session,
     * re-validated against an active assignment on every call; with exactly one active assignment it is
     * chosen automatically. Managers never create a landlord. Returns null when a manager must choose.
     *
     * @throws AuthorizationException when the active role has no landlord context
     */
    public function resolve(Request $request): ?Landlord
    {
        $this->current->clear();
        $this->access->flush();

        $user = $request->user();

        if (! $user instanceof User) {
            throw new AuthorizationException;
        }

        $landlord = match ($user->activeRole()) {
            Role::Landlord => $this->resolver->forOwner($user),
            Role::Manager => $this->forManager($request, $user),
            default => throw new AuthorizationException,
        };

        if ($landlord !== null) {
            $this->current->set($landlord);
        }

        return $landlord;
    }

    /**
     * Read-only guess at the landlord the user would act for, for navigation outside landlord-context routes.
     * Never writes the session, never creates a landlord and never sets CurrentLandlord.
     */
    public function peek(Request $request): ?Landlord
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return null;
        }

        return match ($user->activeRole()) {
            Role::Landlord => Landlord::query()->where('owner_user_id', $user->id)->first(),
            Role::Manager => $this->peekForManager($request, $user),
            default => null,
        };
    }

    public function choose(Request $request, User $user, int $landlordId): bool
    {
        if (! in_array($landlordId, $this->managedLandlordIds($user), true)) {
            return false;
        }

        $request->session()->put(self::SESSION_KEY, $landlordId);

        return true;
    }

    /**
     * Landlords the user can act for in their active role.
     *
     * @return list<array{id: int, display_name: string}>
     */
    public function accessible(User $user): array
    {
        $query = $user->activeRole() === Role::Manager
            ? Landlord::query()->whereIn('id', $this->managedLandlordIds($user))
            : Landlord::query()->where('owner_user_id', $user->id);

        return array_values($query->orderBy('display_name')
            ->get(['id', 'display_name'])
            ->map(fn (Landlord $landlord) => ['id' => $landlord->id, 'display_name' => $landlord->display_name])
            ->all());
    }

    /**
     * @return list<int>
     */
    public function managedLandlordIds(User $user): array
    {
        return array_values(ManagerAssignment::query()
            ->active()
            ->where('manager_user_id', $user->id)
            ->orderBy('landlord_id')
            ->pluck('landlord_id')
            ->map(fn ($id) => (int) $id)
            ->all());
    }

    private function peekForManager(Request $request, User $user): ?Landlord
    {
        $ids = $this->managedLandlordIds($user);
        $chosen = $request->hasSession() ? $request->session()->get(self::SESSION_KEY) : null;
        $chosen = is_numeric($chosen) ? (int) $chosen : null;

        if ($chosen === null || ! in_array($chosen, $ids, true)) {
            if (count($ids) !== 1) {
                return null;
            }

            $chosen = $ids[0];
        }

        return Landlord::query()->find($chosen);
    }

    private function forManager(Request $request, User $user): ?Landlord
    {
        $ids = $this->managedLandlordIds($user);
        $chosen = $request->session()->get(self::SESSION_KEY);
        $chosen = is_numeric($chosen) ? (int) $chosen : null;

        if ($chosen === null || ! in_array($chosen, $ids, true)) {
            if (count($ids) !== 1) {
                $request->session()->forget(self::SESSION_KEY);

                return null;
            }

            $chosen = $ids[0];
            $request->session()->put(self::SESSION_KEY, $chosen);
        }

        return Landlord::query()->findOrFail($chosen);
    }
}
