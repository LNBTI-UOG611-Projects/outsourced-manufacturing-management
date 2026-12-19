<?php

namespace App\Actions\Fortify;

use App\Actions\StaffOnboarding;
use App\Concerns\PasswordValidationRules;
use App\Models\User;
use Illuminate\Auth\Events\Verified;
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

        $verified = DB::transaction(function () use ($user, $validated): bool {
            $current = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            if ($current->account_status !== 'active') {
                throw ValidationException::withMessages(['email' => __('passwords.user')]);
            }
            $initialSetup = $current->password_set_at === null;
            $verifyEmail = $initialSetup && ! $current->hasVerifiedEmail();
            $current->forceFill([
                'password_hash' => $validated['password'],
                'password_set_at' => $current->password_set_at ?? now(),
                'email_verified_at' => $verifyEmail ? now() : $current->email_verified_at,
            ])->saveOrFail();
            if ($initialSetup && StaffOnboarding::ready($current)) {
                DB::table('iomdms.company_staff')->where('user_id', $current->user_id)
                    ->where('onboarding_status', 'pending')->update([
                        'onboarding_status' => 'completed',
                        'onboarding_completed_at' => now(),
                    ]);
            }

            return $verifyEmail;
        });
        $user->refresh();
        if ($verified) {
            DB::afterCommit(fn () => event(new Verified($user)));
        }
    }
}
