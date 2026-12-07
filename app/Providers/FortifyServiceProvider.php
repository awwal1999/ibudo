<?php

namespace App\Providers;

use App\Actions\Fortify\CreateNewUser;
use App\Models\User;
use App\Modules\Identity\Support\PhoneNumber;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Laravel\Fortify\Fortify;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureActions();
        $this->configureViews();
        $this->configureRateLimiting();
        $this->configureAuthentication();
    }

    /**
     * Configure Fortify actions.
     */
    private function configureActions(): void
    {
        Fortify::createUsersUsing(CreateNewUser::class);
    }

    /**
     * Configure Fortify views.
     */
    private function configureViews(): void
    {
        Fortify::loginView(fn (Request $request) => Inertia::render('auth/login', [
            'canResetPassword' => true,
            'status' => $request->session()->get('status'),
        ]));

        Fortify::registerView(fn () => Inertia::render('auth/register', [
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]));

        Fortify::twoFactorChallengeView(fn () => Inertia::render('auth/two-factor-challenge'));

        Fortify::confirmPasswordView(fn () => Inertia::render('auth/confirm-password'));
    }

    /**
     * Configure rate limiting.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by($request->session()->get('login.id'));
        });

        RateLimiter::for('login', function (Request $request) {
            $input = $request->input(Fortify::username());
            $phone = is_string($input) ? (PhoneNumber::normalize($input) ?? Str::lower($input)) : '';
            $throttleKey = Str::transliterate($phone.'|'.$request->ip());

            return Limit::perMinute(5)->by($throttleKey);
        });

    }

    private function configureAuthentication(): void
    {
        Fortify::authenticateUsing(function (Request $request): ?User {
            $rawPhone = $request->input('phone');
            $password = $request->input('password');
            $phone = is_string($rawPhone) ? PhoneNumber::normalize($rawPhone) : null;
            $user = $phone !== null ? User::where('phone', $phone)->first() : null;

            if ($user === null || ! is_string($password)) {
                // Equalize timing so unknown phones are not distinguishable.
                Hash::check(is_string($password) ? $password : '', self::dummyHash());

                return null;
            }

            return Hash::check($password, $user->password) ? $user : null;
        });
    }

    /**
     * Precomputed bcrypt (cost 12) of a throwaway string, used to equalize login timing.
     */
    private const DUMMY_HASH = '$2y$12$1jPy4eLD636gmUwOdmMjledHWbCfUhCTnlNDxfojkoCZlViEDijXW';

    private static function dummyHash(): string
    {
        return self::DUMMY_HASH;
    }
}
