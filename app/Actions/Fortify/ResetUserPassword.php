<?php

namespace App\Actions\Fortify;

use App\Concerns\PasswordValidationRules;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\ResetsUserPasswords;

class ResetUserPassword implements ResetsUserPasswords
{
    use PasswordValidationRules;

    /**
     * Validate and reset the user's forgotten password.
     *
     * @param  array<string, string>  $input
     */
    public function reset(User $user, array $input): void
    {
        $validated = Validator::make($input, [
            'password' => $this->passwordRules(),
        ])->validate();

        DB::transaction(function () use ($user, $validated): void {
            $current = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            if ($current->account_status !== 'active') {
                throw ValidationException::withMessages(['email' => __('passwords.user')]);
            }
            $current->forceFill(['password_hash' => $validated['password']])->saveOrFail();
        });
        $user->refresh();
    }
}
