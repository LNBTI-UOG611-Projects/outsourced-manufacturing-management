<?php

namespace App\Providers;

use App\Http\Middleware\EnforceActiveAccountSession;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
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
        $this->configureDefaults();
        Event::listen(Login::class, function (Login $event): void {
            $user = $event->user;
            if (! $user instanceof User || $event->guard !== 'web') {
                return;
            }

            $fingerprint = session()->pull(EnforceActiveAccountSession::FIRST_FACTOR_KEY);
            if (Auth::guard('web')->viaRemember()) {
                $fingerprint = DB::transaction(function () use ($user): ?string {
                    $current = User::query()->whereKey($user->getKey())->lockForUpdate()->first();
                    if ($current === null || $current->account_status !== 'active'
                        || $current->getRememberToken() !== $user->getRememberToken()) {
                        return null;
                    }

                    return $current->sessionFingerprint();
                });
            }

            session()->put(EnforceActiveAccountSession::FINGERPRINT_KEY, $fingerprint);
        });
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
