<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class EnforceActiveAccountSession
{
    public const FINGERPRINT_KEY = 'account_session_fingerprint';

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->isRevoked($request)) {
            return $this->deny($request);
        }

        $response = $next($request);

        return $this->afterResponse($request, $response);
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
        if ($current === null || $current->account_status !== 'active') {
            return true;
        }
        $fingerprint = $request->session()->get(self::FINGERPRINT_KEY);
        if ($fingerprint === null || ! is_string($fingerprint) || ! hash_equals($current->sessionFingerprint(), $fingerprint)) {
            $wasDeactivated = DB::table('iomdms.audit_logs')->where('entity_type', 'system_users')->where('entity_id', $user->getKey())->where('action', 'account.deactivated')->exists();
            if ($wasDeactivated) {
                return true;
            }
            $request->session()->put(self::FINGERPRINT_KEY, $current->sessionFingerprint());

            return false;
        }

        return false;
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
