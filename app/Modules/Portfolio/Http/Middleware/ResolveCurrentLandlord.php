<?php

namespace App\Modules\Portfolio\Http\Middleware;

use App\Modules\Portfolio\Access\LandlordContext;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class ResolveCurrentLandlord
{
    /**
     * Landlord id the page was rendered for, sent by the frontend on every write. Guards against a stale tab
     * writing to a landlord after another tab switched landlord or active role.
     */
    public const HEADER = 'X-Landlord-Id';

    public function __construct(private readonly LandlordContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $landlord = $this->context->resolve($request);

        if ($landlord === null) {
            return redirect()->route('landlord-context.edit');
        }

        if ($this->isStaleWrite($request, $landlord->id)) {
            Inertia::flash('toast', [
                'type' => 'error',
                'message' => 'You switched landlord in another tab. Nothing was saved. Check and try again.',
            ]);

            return redirect()->route('dashboard');
        }

        return $next($request);
    }

    private function isStaleWrite(Request $request, int $landlordId): bool
    {
        if ($request->isMethodSafe() || ! $request->headers->has(self::HEADER)) {
            return false;
        }

        $sent = (string) $request->headers->get(self::HEADER);

        return ! ctype_digit($sent) || (int) $sent !== $landlordId;
    }
}
