<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Developer-only surface. Hiding the URL is not the gate; this is. */
class EnsureSuperadmin
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user() || $request->user()->is_superadmin !== true) {
            abort(403, 'Superadmin access only.');
        }

        return $next($request);
    }
}
