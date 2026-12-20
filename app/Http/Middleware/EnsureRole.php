<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Usage: ->middleware('role:organizer,super_admin')
 * The super admin passes every role check (section 4: "All").
 */
class EnsureRole
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();

        if (! $user) {
            abort(401);
        }

        if ($user->status !== 'active') {
            abort(403, __('auth.suspended'));
        }

        if (! $user->isSuperAdmin() && ! $user->hasRole(...$roles)) {
            abort(403, __('auth.forbidden'));
        }

        return $next($request);
    }
}
