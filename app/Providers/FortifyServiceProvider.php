<?php

namespace App\Providers;

use App\Actions\Fortify\ResetUserPassword;
use App\Actions\StaffOnboarding;
use App\Http\Middleware\EnforceActiveAccountSession;
use App\Models\User;
use App\UserRole;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureActions();
        $this->configureAuthentication();
        $this->configureViews();
        $this->configureRateLimiting();
    }

    /**
     * Configure Fortify actions.
     */
    private function configureActions(): void
    {
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
    }

    /**
     * Allow only active users to sign in.
     */
    private function configureAuthentication(): void
    {
        Fortify::authenticateUsing(function (Request $request): ?User {
            $request->session()->forget(EnforceActiveAccountSession::FIRST_FACTOR_KEY);
            $email = trim((string) $request->input(Fortify::username()));
            $password = (string) $request->input('password');

            return DB::transaction(function () use ($request, $email, $password): ?User {
                $user = User::query()
                    ->whereRaw('LOWER(email) = LOWER(?)', [$email])
                    ->where('account_status', 'active')
                    ->lockForUpdate()
                    ->first();

                if ($user === null || ($user->supportedRole() !== UserRole::Admin && $user->password_set_at === null) || ! Hash::check($password, $user->getAuthPassword())) {
                    return null;
                }
                if (StaffOnboarding::ready($user)) {
                    DB::table('iomdms.company_staff')->where('user_id', $user->user_id)
                        ->where('onboarding_status', 'pending')->update([
                            'onboarding_status' => 'completed',
                            'onboarding_completed_at' => now(),
                        ]);
                } elseif ($user->supportedRole() === UserRole::Worker) {
                    // Keep legacy completion flags from bypassing missing location setup.
                    DB::table('iomdms.company_staff')->where('user_id', $user->user_id)
                        ->where('onboarding_status', 'completed')->update([
                            'onboarding_status' => 'pending',
                            'onboarding_completed_at' => null,
                        ]);
                }

                if (filled($user->two_factor_secret)) {
                    $request->session()->put(EnforceActiveAccountSession::CHALLENGE_KEY, $user->twoFactorChallengeFingerprint());
                }
                $request->session()->put(EnforceActiveAccountSession::FIRST_FACTOR_KEY, $user->sessionFingerprint());

                return $user;
            });
        });
    }

    /**
     * Configure Fortify views.
     */
    private function configureViews(): void
    {
        Fortify::loginView(fn (Request $request) => Inertia::render('auth/login', [
            'canResetPassword' => Features::enabled(Features::resetPasswords()),
            'status' => $request->session()->get('status'),
        ]));

        Fortify::resetPasswordView(fn (Request $request) => Inertia::render('auth/reset-password', [
            'email' => $request->email,
            'token' => $request->route('token'),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]));

        Fortify::requestPasswordResetLinkView(fn (Request $request) => Inertia::render('auth/forgot-password', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::verifyEmailView(fn (Request $request) => Inertia::render('auth/verify-email', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::confirmPasswordView(
            fn () => Inertia::render('auth/confirm-password')
        );

        Fortify::twoFactorChallengeView(
            fn () => Inertia::render('auth/two-factor-challenge')
        );
    }

    /**
     * Configure rate limiting.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('login', function (Request $request) {
            $throttleKey = Str::transliterate(
                Str::lower((string) $request->input(Fortify::username())).'|'.$request->ip()
            );

            return Limit::perMinute(5)->by($throttleKey);
        });

        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by(
                (string) $request->session()->get('login.id', $request->ip())
            );
        });
    }
}
