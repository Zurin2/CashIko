<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * App routes require an onboarded Business; new users land on /onboarding.
 * A staff account already belongs to a Business (via business_id) but owns
 * none, so it must never be sent back to onboarding.
 */
class EnsureBusinessExists
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user->isStaff()) {
            if (! $user->business || ! $user->branch || ! $user->branch->is_active) {
                abort(403, 'Your staff account is not assigned to an active branch.');
            }

            return $next($request);
        }

        if (! $user->business) {
            return redirect()->to('/onboarding');
        }

        return $next($request);
    }
}
