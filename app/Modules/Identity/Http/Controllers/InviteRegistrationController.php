<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Identity\Invites\InviteHandlers;
use App\Modules\Identity\Invites\InviteService;
use App\Modules\Identity\Models\Invite;
use App\Modules\Identity\Support\PhoneNumber;
use Illuminate\Auth\Events\Registered;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Registration for invitees whose phone has no account yet. The phone is fixed to the invite phone and
 * the account starts with no role: AcceptInvite grants the invited role (never landlord) once the phone
 * is verified. Public registration is unchanged.
 */
class InviteRegistrationController extends Controller
{
    use PasswordValidationRules, ProfileValidationRules;

    public function __construct(
        private readonly InviteService $invites,
        private readonly InviteHandlers $handlers,
    ) {}

    public function create(string $token): Response|RedirectResponse
    {
        $invite = $this->openInviteForNewUser($token);

        if ($invite === null) {
            return to_route('invites.show', ['token' => $token]);
        }

        return Inertia::render('auth/invite-register', [
            'token' => $token,
            'maskedPhone' => PhoneNumber::mask($invite->phone),
            'description' => $this->handlers->for($invite->role)->describe($invite),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]);
    }

    public function store(Request $request, string $token): RedirectResponse
    {
        $invite = $this->openInviteForNewUser($token);

        if ($invite === null) {
            return to_route('invites.show', ['token' => $token]);
        }

        $email = $request->input('email');
        $request->merge(['email' => is_string($email) && trim($email) !== '' ? Str::lower(trim($email)) : null]);

        $validated = $request->validate([
            ...$this->profileRules(),
            'password' => $this->passwordRules(),
        ]);

        try {
            $user = User::create([
                'name' => $validated['name'],
                'phone' => $invite->phone,
                'email' => $validated['email'] ?? null,
                'password' => $validated['password'],
            ]);
        } catch (UniqueConstraintViolationException) {
            return to_route('invites.show', ['token' => $token]);
        }

        event(new Registered($user));

        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->put('url.intended', route('invites.show', ['token' => $token]));

        return to_route('phone.verification.notice');
    }

    private function openInviteForNewUser(string $token): ?Invite
    {
        $invite = $this->invites->findByToken($token);

        if ($invite === null || ! $invite->isPending() || User::query()->where('phone', $invite->phone)->exists()) {
            return null;
        }

        return $invite;
    }
}
