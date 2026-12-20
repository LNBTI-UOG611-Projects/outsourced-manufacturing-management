<?php

namespace App\Http\Controllers\Admin;

use App\Accounts\AccountResponsibilities;
use App\Accounts\ChangeAccountStatus;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\UserRole;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class AccountLifecycleController extends Controller
{
    public function show(Request $request, User $account): JsonResponse
    {
        $this->authorizeAdministrator($request);

        return response()->json(['warnings' => app(AccountResponsibilities::class)->warnings($account)]);
    }

    public function update(Request $request, User $account): RedirectResponse
    {
        $this->authorizeAdministrator($request);

        return to_route('admin.accounts')->with('account_notice', app(ChangeAccountStatus::class)->handle($request, $account));
    }

    private function authorizeAdministrator(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && $actor->supportedRole() === UserRole::Admin && $actor->account_status === 'active' && $actor->hasVerifiedEmail(), 403);

        return $actor;
    }
}
