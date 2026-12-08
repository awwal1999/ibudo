<?php

namespace App\Modules\Portfolio\Http\Middleware;

use App\Modules\Portfolio\Access\LandlordContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ResolveCurrentLandlord
{
    public function __construct(private readonly LandlordContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->context->resolve($request) === null) {
            return redirect()->route('landlord-context.edit');
        }

        return $next($request);
    }
}
