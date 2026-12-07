<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Identity\Enums\OtpPurpose;
use App\Modules\Identity\Otp\OtpService;
use App\Modules\Identity\Otp\OtpThrottledException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class PhoneVerificationController extends Controller
{
    public function __construct(private readonly OtpService $otp) {}

    public function show(Request $request): Response|RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->hasVerifiedPhone()) {
            return redirect()->intended(route('dashboard', absolute: false));
        }

        return Inertia::render('auth/verify-phone', [
            'phone' => $user->phone,
            'status' => $request->session()->get('status'),
        ]);
    }

    public function send(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->hasVerifiedPhone()) {
            return redirect()->route('dashboard');
        }

        try {
            $this->otp->send($user->phone, OtpPurpose::Verify);
        } catch (OtpThrottledException $e) {
            return back()->withErrors(['code' => "Please wait {$e->retryAfterSeconds} seconds before requesting a new code."]);
        }

        return back()->with('status', 'code-sent');
    }

    public function verify(Request $request): RedirectResponse
    {
        $validated = $request->validate(['code' => ['required', 'digits:6']]);

        /** @var User $user */
        $user = $request->user();

        if (! $this->otp->verify($user->phone, OtpPurpose::Verify, $validated['code'])) {
            return back()->withErrors(['code' => 'The code is invalid or has expired.']);
        }

        $user->markPhoneAsVerified();

        return redirect()->intended(route('dashboard', absolute: false));
    }
}
