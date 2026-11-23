<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserHasPermission
{
    // Used on a route like: ->middleware('permission:products.create')
    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $user = $request->user();

        // Not logged in at all
        if (! $user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        // A disabled account is refused, even if its token is still valid
        if (! $user->is_active) {
            return response()->json(['message' => 'This account has been disabled.'], 403);
        }

        // Logged in, but none of the user's roles give this permission
        if (! $user->hasPermission($permission)) {
            return response()->json(['message' => 'You do not have permission to do this.'], 403);
        }

        return $next($request);
    }
}
