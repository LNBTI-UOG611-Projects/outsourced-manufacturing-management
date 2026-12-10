<?php

namespace App\Actions;

use App\Http\Middleware\EnforceActiveAccountSession;
use App\Models\User;
use App\UserRole;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class LockAdministratorForAccountWrite
{
    public static function authorize(Request $request, User $actor): User
    {
        DB::select('SELECT pg_advisory_xact_lock(?)', [81219001]);
        $current = User::query()->whereKey($actor->getKey())->lockForUpdate()->first();

        abort_unless($current instanceof User && $current->supportedRole() === UserRole::Admin
            && $current->hasVerifiedEmail() && EnforceActiveAccountSession::matchesSession($request, $current), 403);

        return $current;
    }
}
