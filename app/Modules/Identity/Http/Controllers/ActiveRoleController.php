<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Identity\Enums\Role;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ActiveRoleController extends Controller
{
    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'role' => ['required', Rule::enum(Role::class)],
        ]);

        /** @var User $user */
        $user = $request->user();
        $role = Role::from($validated['role']);

        abort_unless($user->hasRole($role->value), 403);

        $user->switchRole($role);

        return redirect()->route('dashboard');
    }
}
