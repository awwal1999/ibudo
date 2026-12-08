<?php

namespace Tests\Concerns;

use App\Models\User;
use App\Modules\Identity\Enums\Role;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Portfolio\Enums\ManagerScope;
use App\Modules\Portfolio\Models\Landlord;
use App\Modules\Portfolio\Models\ManagerAssignment;
use App\Modules\Portfolio\Models\Property;

trait CreatesManagers
{
    /**
     * @param  list<LandlordPermission>  $permissions
     * @param  list<Property>  $properties
     */
    protected function createManager(
        Landlord $landlord,
        ManagerScope $scope = ManagerScope::All,
        array $permissions = [],
        array $properties = [],
        ?User $user = null,
    ): ManagerAssignment {
        $user ??= User::factory()->create();

        if (! $user->hasRole(Role::Manager->value)) {
            $user->assignRole(Role::Manager->value);
        }
        $user->switchRole(Role::Manager);

        $assignment = ManagerAssignment::factory()->for($landlord)->create([
            'manager_user_id' => $user->id,
            'scope' => $scope,
            'permissions' => array_map(fn (LandlordPermission $permission) => $permission->value, $permissions),
        ]);
        $assignment->properties()->sync(array_map(fn (Property $property) => $property->id, $properties));

        return $assignment->load('manager');
    }
}
