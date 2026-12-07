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
            } catch (OtpThrottledException $e) {
                return back()->withErrors(['phone' => "Please wait {$e->retryAfterSeconds} seconds before requesting a new code."]);
            }
        }

        return redirect()
            ->route('password.reset', ['phone' => $phone])
            ->with('status', 'If an account exists for this number, we sent a code by SMS.');
    }

    public function edit(Request $request): Response
    {
        return Inertia::render('auth/reset-password', [
            'phone' => (string) $request->query('phone', ''),
            'status' => $request->session()->get('status'),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'phone' => ['required', 'string'],
            'code' => ['required', 'digits:6'],
            'password' => ['required', 'string', Password::defaults(), 'confirmed'],
        ]);

        $phone = PhoneNumber::normalize($validated['phone']);
        $user = $phone === null ? null : User::where('phone', $phone)->first();

        if ($user === null || ! $this->otp->verify($user->phone, OtpPurpose::PasswordReset, $validated['code'])) {
            return back()->withErrors(['code' => 'The code is invalid or has expired.']);
        }

        $user->forceFill([
            'password' => $validated['password'],
            'phone_verified_at' => $user->phone_verified_at ?? now(),
        ])->save();

        return redirect()->route('login')->with('status', 'Your password has been reset. Please log in.');
    }
}
