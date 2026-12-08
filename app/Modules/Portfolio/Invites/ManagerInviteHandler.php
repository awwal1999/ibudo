<?php

namespace App\Modules\Portfolio\Invites;

use App\Models\User;
use App\Modules\Admin\Audit\AuditLogger;
use App\Modules\Identity\Contracts\InviteHandler;
use App\Modules\Identity\Invites\InviteUnavailableException;
use App\Modules\Identity\Models\Invite;
use App\Modules\Portfolio\Access\LandlordContext;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Portfolio\Enums\ManagerScope;
use App\Modules\Portfolio\Models\Landlord;
use App\Modules\Portfolio\Models\ManagerAssignment;
use App\Modules\Portfolio\Models\Property;
use Illuminate\Database\UniqueConstraintViolationException;

final class ManagerInviteHandler implements InviteHandler
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function describe(Invite $invite): string
    {
        $name = Landlord::query()->whereKey($invite->landlord_id)->value('display_name');

        return 'help manage '.(is_string($name) ? $name : 'a landlord')."'s properties";
    }

    public function accept(Invite $invite, User $user): void
    {
        $landlord = Landlord::query()->findOrFail($invite->landlord_id);

        if ($landlord->owner_user_id === $user->id) {
            throw new InviteUnavailableException('You cannot be a manager of your own account.');
        }

        $scope = ManagerScope::tryFrom((string) ($invite->payload['scope'] ?? '')) ?? ManagerScope::Selected;
        $requestedProperties = $invite->payload['property_ids'] ?? [];
        $propertyIds = $scope === ManagerScope::Selected && is_array($requestedProperties)
            ? Property::query()
                ->where('landlord_id', $landlord->id)
                ->whereIn('id', array_map('intval', $requestedProperties))
                ->orderBy('id')
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all()
            : [];
        if ($scope === ManagerScope::Selected && $propertyIds === []) {
            // Every property named in the invite was deleted (or never belonged to this landlord).
            throw new InviteUnavailableException('The properties in this invite no longer exist.');
        }

        $requestedPermissions = $invite->payload['permissions'] ?? [];
        $permissions = is_array($requestedPermissions)
            ? array_map(fn (LandlordPermission $permission) => $permission->value, LandlordPermission::filterAssignable($requestedPermissions))
            : [];

        $assignment = ManagerAssignment::query()
            ->active()
            ->where('manager_user_id', $user->id)
            ->where('landlord_id', $landlord->id)
            ->lockForUpdate()
            ->first() ?? new ManagerAssignment;
        $before = $assignment->exists ? [
            'scope' => $assignment->scope->value,
            'property_ids' => array_values($assignment->properties()
                ->orderBy('properties.id')
                ->pluck('properties.id')
                ->map(fn ($id) => (int) $id)
                ->all()),
            'permissions' => array_map(fn (LandlordPermission $permission) => $permission->value, $assignment->permissionList()),
        ] : [];

        try {
            $assignment->forceFill([
                'manager_user_id' => $user->id,
                'landlord_id' => $landlord->id,
                'scope' => $scope,
                'permissions' => $permissions,
            ])->save();
        } catch (UniqueConstraintViolationException) {
            // A concurrent acceptance created the active assignment first (manager_assignments_one_active).
            throw new InviteUnavailableException('You already manage this landlord.');
        }
        $assignment->properties()->sync($propertyIds);

        session()->put(LandlordContext::SESSION_KEY, $landlord->id);

        $this->audit->record('manager.assigned', $assignment, $before, [
            'scope' => $scope->value,
            'property_ids' => $propertyIds,
            'permissions' => $permissions,
            'invite_id' => $invite->id,
        ], landlordId: $landlord->id);
    }
}
