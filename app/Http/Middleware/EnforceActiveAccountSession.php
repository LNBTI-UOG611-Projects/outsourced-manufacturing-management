<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Fortify;
use Symfony\Component\HttpFoundation\Response;

class EnforceActiveAccountSession
{
    public const FINGERPRINT_KEY = 'account_session_fingerprint';

    public const CHALLENGE_KEY = 'pending_two_factor_fingerprint';

    public const FIRST_FACTOR_KEY = 'first_factor_session_fingerprint';

    public static function matchesSession(Request $request, User $user): bool
    {
        $fingerprint = $request->session()->get(self::FINGERPRINT_KEY);

        return $user->account_status === 'active'
            && is_string($fingerprint)
            && hash_equals($user->sessionFingerprint(), $fingerprint);
    }

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->isRevoked($request)) {
            return $this->deny($request);
        }

        if ($request->routeIs('two-factor.login', 'two-factor.login.store') && $request->session()->has('login.id')) {
            return DB::transaction(function () use ($request, $next): Response {
                $user = User::query()->whereKey($request->session()->get('login.id'))->lockForUpdate()->first();
                $fingerprint = $request->session()->get(self::CHALLENGE_KEY);
                if ($user === null || $user->account_status !== 'active' || ! is_string($fingerprint)
                    || ! hash_equals($user->twoFactorChallengeFingerprint(), $fingerprint)) {
                    return $this->deny($request);
                }

                $response = $next($request);
                if ($request->user() instanceof User) {
                    $request->session()->forget([self::CHALLENGE_KEY, self::FIRST_FACTOR_KEY, 'login.remember']);
                }

                return $this->afterResponse($request, $response);
            });
        }

        if ($request->routeIs('password.email', 'password.update')) {
            $email = $request->input(Fortify::email());
            if (is_string($email) && trim($email) !== '') {
                return DB::transaction(function () use ($request, $next, $email): Response {
                    $current = User::query()->whereRaw('LOWER(email) = LOWER(?)', [trim($email)])->lockForUpdate()->first();
                    if ($current === null || $current->account_status !== 'active') {
                        throw ValidationException::withMessages([Fortify::email() => __('passwords.user')]);
                    }

                    // Keep Fortify's token check, credential write, and token consumption under one lock.
                    return $next($request);
                });
            }
        }

        if ($this->requiresAuthenticatedLock($request) && $request->user() instanceof User) {
            return DB::transaction(function () use ($request, $next): Response {
                $user = User::query()->whereKey($request->user()->getKey())->lockForUpdate()->first();
                if ($user === null || ! self::matchesSession($request, $user)) {
                    return $this->deny($request);
                }

                $request->user()->refresh();

                return $this->afterResponse($request, $next($request));
            });
        }

        $response = $next($request);

        return $this->afterResponse($request, $response);
    }

    private function requiresAuthenticatedLock(Request $request): bool
    {
        return $request->routeIs(
            'two-factor.enable', 'two-factor.disable', 'two-factor.confirm', 'two-factor.regenerate-recovery-codes',
            'verification.verify', 'verification.send', 'password.confirm.store', 'logout',
        );
    }

    private function afterResponse(Request $request, Response $response): Response
    {
        if ($this->isRevoked($request)) {
            return $this->deny($request);
        }

        return $response;
    }

    private function isRevoked(Request $request): bool
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return false;
        }
        $current = User::query()->whereKey($user->getKey())->first();

        return $current === null || ! self::matchesSession($request, $current);
    }

    private function deny(Request $request): Response
    {
        Auth::guard('web')->logoutCurrentDevice();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        if ($request->is('session-status')) {
            return response()->json(['identity' => null]);
        }

        return $request->expectsJson() ? response()->json(['message' => 'Account session has expired.'], 401) : redirect()->route('login');
    }
}
