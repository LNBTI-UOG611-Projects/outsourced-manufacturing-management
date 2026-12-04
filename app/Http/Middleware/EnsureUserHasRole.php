<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\UserRole;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserHasRole
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $role = $user->supportedRole();
        abort_unless($role instanceof UserRole && in_array($role->value, $roles, true), 403);

        return $next($request);
    }
}
