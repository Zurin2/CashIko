<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Server-side section gate for staff. The sidebar hides these links, but a
 * typed URL must also be refused. Owners (role admin) pass straight through.
 *
 * Staff may only touch the day-to-day screens for their own branch: home, POS,
 * stock, utang and expenses. Business-wide screens (reports, daily, branches,
 * assistant, pricing, settings, data reset, staff management) stay owner-only.
 */
class EnsureStaffSection
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || $user->isAdmin()) {
            return $next($request);
        }

        foreach ([
            'home',
            'more',
            'sales', 'sales/*',
            'stock', 'stock/*',
            'products', 'products/*',
            'photos',
            'utang', 'utang/*',
            'customers/*',
            'expenses', 'expenses/*',
        ] as $pattern) {
            if ($request->is($pattern)) {
                return $next($request);
            }
        }

        abort(403, 'Staff accounts cannot access this section.');
    }
}
