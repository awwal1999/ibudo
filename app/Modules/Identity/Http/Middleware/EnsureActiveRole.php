<?php

namespace App\Modules\Identity\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureActiveRole
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();
        $active = $user instanceof User ? $user->activeRole()?->value : null;

        abort_unless($active !== null && in_array($active, $roles, true), 403);

        return $next($request);
    }
}
