<?php

namespace App\Modules\Portfolio\Access;

use App\Models\User;
use App\Modules\Portfolio\Models\Landlord;

final class LandlordResolver
{
    public function forOwner(User $user): Landlord
    {
        return Landlord::query()->firstOrCreate(
            ['owner_user_id' => $user->id],
            ['display_name' => $user->name],
        );
    }
}
