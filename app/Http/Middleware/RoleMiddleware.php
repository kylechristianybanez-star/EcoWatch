<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;

/** Usage: ->middleware('role:cgso')  or  'role:resident,official' */
class RoleMiddleware
{
    public function handle(Request $request, Closure $next, string ...$roles)
    {
        /** @var User|null $user */
        $user = $request->user();
        if (! $user) {
            return redirect()->route('login');
        }
        if (! $user->isRole(...$roles)) {
            abort(403, 'You are not allowed to access this page.');
        }

        return $next($request);
    }
}
