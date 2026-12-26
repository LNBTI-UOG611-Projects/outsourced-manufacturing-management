<?php

namespace App\Http\Controllers\Settings;

use App\Actions\StaffOnboarding;
use App\Actions\WriteStaffProfile;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnforceActiveAccountSession;
use App\Http\Requests\Settings\ProfileUpdateRequest;
use App\Manufacturing\WorkerQualifications;
use App\Models\User;
use App\UserRole;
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
use Laravel\Fortify\Features;
use Throwable;

class ProfileController extends Controller
{
    /**
     * Show the user's profile settings page.
     */
    public function edit(Request $request, WorkerQualifications $qualifications): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $staff = DB::table('iomdms.company_staff')->where('user_id', $user->user_id)
            ->first(['employee_code', 'contact_no', 'nic']);
        $worker = $user->supportedRole() === UserRole::Worker
            ? DB::table('iomdms.outside_workers as worker')->join('iomdms.zones as zone', 'zone.zone_id', '=', 'worker.zone_id')
                ->where('worker.user_id', $user->user_id)->first(['worker.address', 'worker.latitude', 'worker.longitude', 'zone.zone_name'])
            : null;
        $driver = $user->supportedRole() === UserRole::Driver
            ? DB::table('iomdms.delivery_staff as driver')->join('iomdms.zones as zone', 'zone.zone_id', '=', 'driver.zone_id')
                ->where('driver.user_id', $user->user_id)->first(['driver.licence_no', 'zone.zone_name'])
            : null;

        return Inertia::render('settings/profile', [
            'mustVerifyEmail' => $request->user() instanceof MustVerifyEmail,
            'status' => $request->session()->get('status'),
            'staff' => $staff,
            'worker' => $worker,
            'driver' => $driver,
            'qualifications' => $user->supportedRole() === UserRole::Worker ? $qualifications->details($user)['qualifications'] : null,
            'hasPhoto' => StaffOnboarding::hasPhoto($user),
            'passwordEstablished' => $user->password_set_at !== null,
            'passwordRules' => \Illuminate\Validation\Rules\Password::defaults()->toPasswordRulesString(),
            'twoFactorStatus' => match (true) {
                ! Features::enabled(Features::twoFactorAuthentication()) => null,
                filled($user->two_factor_confirmed_at) => 'enabled',
                filled($user->two_factor_secret) => 'pending',
                default => 'disabled',
            },
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        try {
            [$user, $emailChanged] = DB::transaction(function () use ($request): array {
                DB::select('select pg_advisory_xact_lock(?)', [81219001]);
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
                WriteStaffProfile::update($user, $request->safe()->only(['contact_no', 'nic', 'address', 'licence_no']));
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
