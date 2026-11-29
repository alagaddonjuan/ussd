<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureWorkspacePermission
{
    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $user = $request->user();
        if (! $user) {
            abort(401);
        }

        if (! $user->hasWorkspacePermission($permission)) {
            $role = $user->workspaceRoleName();
            abort(403, "Your workspace role ({$role}) does not have permission ({$permission}) for this action.");
        }

        return $next($request);
    }
}
