<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnforceActiveAccountSession;
use App\Http\Requests\Settings\PasswordUpdateRequest;
use App\Http\Requests\Settings\TwoFactorAuthenticationRequest;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password as PasswordBroker;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\Features;

class SecurityController extends Controller
{
    public function verifyCurrentPassword(Request $request): RedirectResponse
    {
        $data = $request->validate(['current_password' => ['required', 'string']]);
        DB::transaction(function () use ($request, $data): void {
            $current = User::query()->whereKey($request->user()->getKey())->lockForUpdate()->firstOrFail();
            abort_unless($current->hasVerifiedEmail() && EnforceActiveAccountSession::matchesSession($request, $current), 403);
            if (! Hash::check($data['current_password'], $current->getAuthPassword())) {
                throw ValidationException::withMessages(['current_password' => __('The provided password does not match your current password.')]);
            }
        });

        return back();
    }

    /**
     * Show the user's security settings page.
     */
    public function edit(TwoFactorAuthenticationRequest $request): Response
    {
        $user = $request->user();

        return Inertia::render('settings/security', [
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
            'twoFactorStatus' => match (true) {
                ! Features::enabled(Features::twoFactorAuthentication()) => null,
                filled($user->two_factor_confirmed_at) => 'enabled',
                filled($user->two_factor_secret) => 'pending',
                default => 'disabled',
            },
        ]);
    }

    /**
     * Update the user's password.
     */
    public function update(PasswordUpdateRequest $request): RedirectResponse
    {
        $fingerprint = DB::transaction(function () use ($request): string {
            $current = User::query()->whereKey($request->user()->getKey())->lockForUpdate()->firstOrFail();
            abort_unless($current->hasVerifiedEmail() && EnforceActiveAccountSession::matchesSession($request, $current), 403);
            if (! Hash::check($request->validated('current_password'), $current->getAuthPassword())) {
                throw ValidationException::withMessages(['current_password' => __('The provided password does not match your current password.')]);
            }
            $current->forceFill([
                'password_hash' => $request->validated('password'),
                'remember_token' => Str::random(60),
            ])->saveOrFail();
            PasswordBroker::broker()->deleteToken($current);

            return $current->sessionFingerprint();
        });
        $request->session()->put(EnforceActiveAccountSession::FINGERPRINT_KEY, $fingerprint);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __('Password updated.'),
        ]);

        return back();
    }
}
