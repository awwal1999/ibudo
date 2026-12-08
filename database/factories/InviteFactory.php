<?php

namespace Database\Factories;

use App\Models\User;
use App\Modules\Identity\Enums\Role;
use App\Modules\Identity\Models\Invite;
use App\Modules\Portfolio\Models\Landlord;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Invite>
 */
class InviteFactory extends Factory
{
    protected $model = Invite::class;

    public function definition(): array
    {
        return [
            'inviter_user_id' => User::factory(),
            'landlord_id' => Landlord::factory(),
            'phone' => '+234806'.fake()->unique()->numerify('#######'),
            'email' => null,
            'role' => Role::Manager,
            'target_type' => null,
            'target_id' => null,
            'payload' => [],
            'token_hash' => Invite::hashToken(Str::random(48)),
            'expires_at' => now()->addDays(7),
        ];
    }

    public function expired(): static
    {
        return $this->state(fn () => ['expires_at' => now()->subDay()]);
    }

    public function revoked(): static
    {
        return $this->state(fn () => ['revoked_at' => now()]);
    }

    public function accepted(User $user): static
    {
        return $this->state(fn () => ['accepted_at' => now(), 'accepted_user_id' => $user->id]);
    }
}
