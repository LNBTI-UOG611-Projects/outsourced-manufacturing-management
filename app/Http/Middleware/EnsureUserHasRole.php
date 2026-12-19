<?php

namespace App\Http\Middleware;

use App\Actions\StaffOnboarding;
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

        abort_unless($user->account_status === 'active', 403);
        if (! $user->hasVerifiedEmail()) {
            abort_if($request->expectsJson(), 403);

            return redirect()->guest(route('verification.notice'));
        }
        if ($role !== UserRole::Admin && ! StaffOnboarding::ready($user, 'completed')) {
            abort_if($request->expectsJson(), 403);

            return to_route('onboarding.show', status: 303);
        }

        return $next($request);
    }
}
