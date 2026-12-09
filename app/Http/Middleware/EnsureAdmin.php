<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Only the business owner (role admin) may manage staff or branches. */
class EnsureAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user() || $request->user()->isStaff()) {
            abort(403, 'Only the shop owner can do that.');
        }

        return $next($request);
    }
}
