<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Identity\Invites\AcceptInvite;
use App\Modules\Identity\Invites\InviteHandlers;
use App\Modules\Identity\Invites\InvitePhoneMismatchException;
use App\Modules\Identity\Invites\InviteService;
use App\Modules\Identity\Invites\InviteUnavailableException;
use App\Modules\Identity\Models\Invite;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class InviteController extends Controller
{
    public function __construct(
        private readonly InviteService $invites,
        private readonly InviteHandlers $handlers,
    ) {}

    public function show(Request $request, string $token): Response
    {
        $invite = $this->invites->findByToken($token);
        $user = $request->user();

        if ($invite === null) {
            return $this->render($token, 'invalid', 'This invite link is not valid.', null, null);
        }

        if ($user instanceof User && $invite->accepted_at !== null && $invite->accepted_user_id === $user->id) {
            return $this->render($token, 'accepted', 'You have accepted this invite.', $invite, null);
        }

        if (! $invite->isPending()) {
            return $this->render($token, 'unavailable', InviteUnavailableException::forStatus($invite->status())->getMessage(), $invite, null);
        }

        if (! $user instanceof User) {
            redirect()->setIntendedUrl(route('invites.show', ['token' => $token]));
            $viewer = User::query()->where('phone', $invite->phone)->exists() ? 'guest_existing' : 'guest_new';
        } elseif (! $user->hasVerifiedPhone()) {
            redirect()->setIntendedUrl(route('invites.show', ['token' => $token]));
            $viewer = 'unverified';
        } else {
            $viewer = $user->phone === $invite->phone ? 'ready' : 'mismatch';
        }

        return $this->render($token, 'open', null, $invite, $viewer);
    }

    public function accept(Request $request, string $token, AcceptInvite $accept): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $invite = $this->invites->findByToken($token);

        if ($invite === null) {
            return to_route('invites.show', ['token' => $token]);
        }

        try {
            $accepted = $accept->handle($invite, $token, $user);
        } catch (InviteUnavailableException|InvitePhoneMismatchException $e) {
            return back()->withErrors(['invite' => $e->getMessage()]);
        }

        $user->switchRole($accepted->role);
        $request->session()->forget('url.intended');

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Invite accepted.']);

        return to_route('dashboard');
    }

    private function render(string $token, string $state, ?string $message, ?Invite $invite, ?string $viewer): Response
    {
        return Inertia::render('auth/invite', [
            'state' => $state,
            'message' => $message,
            'viewer' => $viewer,
            'token' => $token,
            'invite' => $invite === null ? null : [
                'inviter_name' => $invite->inviter->name,
                'description' => $this->handlers->for($invite->role)->describe($invite),
                'role_label' => $invite->role->label(),
                'expires_on' => $invite->expires_at->toDateString(),
            ],
        ]);
    }
}
