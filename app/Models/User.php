<?php

namespace App\Models;

use App\Modules\Identity\Enums\Role;
use App\Modules\Portfolio\Models\Landlord;
use Database\Factories\UserFactory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Spatie\Permission\Traits\HasRoles;

/**
 * @property int $id
 * @property string $name
 * @property string $phone
 * @property Carbon|null $phone_verified_at
 * @property string|null $email
 * @property string|null $active_role
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'phone', 'email', 'password'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles, Notifiable, TwoFactorAuthenticatable;

    /**
     * @return HasOne<Landlord, $this>
     */
    public function landlord(): HasOne
    {
        return $this->hasOne(Landlord::class, 'owner_user_id');
    }

    public function activeRole(): ?Role
    {
        $held = $this->getRoleNames();

        if ($this->active_role !== null && $held->contains($this->active_role)) {
            $active = Role::tryFrom($this->active_role);

            if ($active !== null) {
                return $active;
            }
        }

        foreach (Role::cases() as $role) {
            if ($held->contains($role->value)) {
                return $role;
            }
        }

        return null;
    }

    public function switchRole(Role $role): void
    {
        if (! $this->hasRole($role->value)) {
            throw new AuthorizationException("User does not hold role [{$role->value}].");
        }

        $this->forceFill(['active_role' => $role->value])->save();
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'phone_verified_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_confirmed_at' => 'datetime',
        ];
    }

    public function hasVerifiedPhone(): bool
    {
        return $this->phone_verified_at !== null;
    }

    public function markPhoneAsVerified(): void
    {
        $this->forceFill(['phone_verified_at' => now()])->save();
    }
}
