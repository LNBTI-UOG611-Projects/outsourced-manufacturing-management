<?php

namespace App\Http\Controllers;

use App\Actions\StaffOnboarding;
use App\Models\User;
use App\UserRole;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $role = $user->supportedRole();
        abort_unless($role instanceof UserRole, 403);

        abort_unless($user->account_status === 'active', 403);
        if (! $user->hasVerifiedEmail()) {
            abort_if($request->expectsJson(), 403);

            return redirect()->guest(route('verification.notice'));
        }
        if ($role !== UserRole::Admin && ! StaffOnboarding::ready($user, 'completed')) {
            abort_if($request->expectsJson(), 403);

            return to_route('onboarding.show', status: 303);
        }

        return to_route($role->dashboardRoute());
    }
}
