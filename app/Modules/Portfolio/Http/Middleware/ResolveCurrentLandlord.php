<?php

namespace App\Modules\Portfolio\Http\Middleware;

use App\Models\User;
use App\Modules\Portfolio\Access\CurrentLandlord;
use App\Modules\Portfolio\Access\LandlordResolver;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ResolveCurrentLandlord
{
    public function __construct(
        private readonly CurrentLandlord $current,
        private readonly LandlordResolver $resolver,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        abort_unless($user instanceof User, 403);

        $this->current->set($this->resolver->forOwner($user));

        return $next($request);
    }
}
