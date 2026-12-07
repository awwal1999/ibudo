<?php

namespace App\Actions\Fortify;

use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Models\User;
use App\Modules\Identity\Enums\Role;
use App\Modules\Identity\Support\PhoneNumber;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Laravel\Fortify\Contracts\CreatesNewUsers;

class CreateNewUser implements CreatesNewUsers
{
    use PasswordValidationRules, ProfileValidationRules;

    /**
     * @param  array<string, string>  $input
     */
    public function create(array $input): User
    {
        $rawPhone = is_string($input['phone'] ?? null) ? $input['phone'] : '';
        $input['phone'] = PhoneNumber::normalize($rawPhone) ?? $rawPhone;
        $input['email'] = ($input['email'] ?? '') === '' ? null : $input['email'];

        if (is_string($input['email'])) {
            $input['email'] = Str::lower($input['email']);
        }

        Validator::make($input, [
            ...$this->profileRules(),
            'phone' => ['required', 'string', 'phone:NG', Rule::unique(User::class, 'phone')],
            'password' => $this->passwordRules(),
        ], [
            'phone.phone' => 'Enter a valid Nigerian phone number.',
        ])->validate();

        return DB::transaction(function () use ($input) {
            $user = User::create([
                'name' => $input['name'],
                'phone' => $input['phone'],
                'email' => $input['email'],
                'password' => $input['password'],
            ]);

            $user->assignRole(Role::Landlord->value);
            $user->switchRole(Role::Landlord);

            return $user;
        });
    }
}
