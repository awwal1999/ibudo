<?php

namespace App\Modules\Portfolio\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Portfolio\Access\LandlordContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class LandlordContextController extends Controller
{
    public function __construct(private readonly LandlordContext $context) {}

    public function edit(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        return Inertia::render('landlord/choose', ['landlords' => $this->context->accessible($user)]);
    }

    public function update(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        abort_unless($this->context->choose($request, $user, $request->integer('landlord_id')), 403);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Switched landlord.']);

        return to_route('dashboard');
    }
}
