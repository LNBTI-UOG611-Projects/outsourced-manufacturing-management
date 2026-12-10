<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnforceActiveAccountSession;
use App\Http\Requests\Settings\ProfileUpdateRequest;
use App\Models\User;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class ProfileController extends Controller
{
    /**
     * Show the user's profile settings page.
     */
    public function edit(Request $request): Response
    {
        return Inertia::render('settings/profile', [
            'mustVerifyEmail' => $request->user() instanceof MustVerifyEmail,
            'status' => $request->session()->get('status'),
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        try {
            [$user, $emailChanged] = DB::transaction(function () use ($request): array {
                $user = User::query()->whereKey($request->user()->getKey())->lockForUpdate()->firstOrFail();
                abort_unless(EnforceActiveAccountSession::matchesSession($request, $user), 403);
                $emailChanged = Str::lower($user->email) !== Str::lower($request->validated('email'));
                if ($user->email !== $request->validated('email')) {
                    Password::broker()->deleteToken($user);
                }
                if ($emailChanged) {
                    $user->email_verified_at = null;
                }
                $user->fill($request->safe()->only(['name', 'email']));
                $user->saveOrFail();

                return [$user, $emailChanged];
            });
        } catch (QueryException $exception) {
            if (($exception->errorInfo[0] ?? null) === '23505' && str_contains($exception->getMessage(), 'uq_system_users_email_ci')) {
                throw ValidationException::withMessages(['email' => 'This email address is already in use.']);
            }

            throw $exception;
        }

        if ($emailChanged) {
            try {
                $user->sendEmailVerificationNotification();
            } catch (Throwable $exception) {
                report($exception);
                Inertia::flash('toast', ['type' => 'warning', 'message' => __('Profile updated. Request a new verification link if the email does not arrive.')]);

                return to_route('profile.edit');
            }
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Profile updated.')]);

        return to_route('profile.edit');
    }
}
