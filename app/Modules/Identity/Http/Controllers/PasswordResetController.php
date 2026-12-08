<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Identity\Enums\OtpPurpose;
use App\Modules\Identity\Otp\OtpService;
use App\Modules\Identity\Otp\OtpThrottledException;
use App\Modules\Identity\Support\PhoneNumber;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

class PasswordResetController extends Controller
{
    public function __construct(private readonly OtpService $otp) {}

    public function create(Request $request): Response
    {
        return Inertia::render('auth/forgot-password', [
            'status' => $request->session()->get('status'),
        ]);
    }

    public function sendCode(Request $request): RedirectResponse
    {
        $request->validate(['phone' => ['required', 'string']]);

        $phone = PhoneNumber::normalize((string) $request->input('phone'));

        if ($phone === null) {
            return back()->withErrors(['phone' => 'Enter a valid Nigerian phone number.']);
        }

        if (User::where('phone', $phone)->exists()) {
            try {
                $this->otp->send($phone, OtpPurpose::PasswordReset);
            } catch (OtpThrottledException) {
                // Swallowed: a throttle error would reveal that the account exists.
            }
        }

        $request->session()->put('password_reset_phone', $phone);

        return redirect()
            ->route('password.reset')
            ->with('status', 'If an account exists for this number, we sent a code by SMS.');
    }

    public function edit(Request $request): Response|RedirectResponse
    {
        $phone = $request->session()->get('password_reset_phone');

        if (! is_string($phone)) {
            return redirect()->route('password.request');
        }

        $phone = PhoneNumber::normalize($phone) ?? $phone;

        return Inertia::render('auth/reset-password', [
            'status' => $request->session()->get('status'),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
            'maskedPhone' => PhoneNumber::mask($phone),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'digits:6'],
            'password' => ['required', 'string', Password::defaults(), 'confirmed'],
        ]);

        $sessionPhone = $request->session()->get('password_reset_phone');
        $phone = is_string($sessionPhone) ? PhoneNumber::normalize($sessionPhone) : null;
        $user = $phone === null ? null : User::where('phone', $phone)->first();

        // Always verify (even for unknown users) to equalize timing.
        $verified = $this->otp->verify($user->phone ?? $phone ?? '', OtpPurpose::PasswordReset, $validated['code']);

        if ($user === null || ! $verified) {
            return back()->withErrors(['code' => 'The code is invalid or has expired.']);
        }

        $user->forceFill([
            'password' => $validated['password'],
            'phone_verified_at' => $user->phone_verified_at ?? now(),
            'remember_token' => Str::random(60),
        ])->save();

        $request->session()->forget('password_reset_phone');

        DB::table(config('session.table', 'sessions'))->where('user_id', $user->id)->delete();

        return redirect()->route('login')->with('status', 'Your password has been reset. Please log in.');
    }
}
