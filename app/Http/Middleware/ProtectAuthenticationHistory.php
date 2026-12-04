<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class ProtectAuthenticationHistory
{
    public function handle(Request $request, Closure $next): Response
    {
        $identity = $request->user()?->getAuthIdentifier();
        if ($request->session()->get('history_identity') !== $identity) {
            Inertia::clearHistory();
        }
        $request->session()->put('history_identity', $identity);
        Inertia::encryptHistory($request->isSecure() || in_array($request->getHost(), ['localhost', '127.0.0.1', '::1'], true));

        if ($request->isMethod('POST') && $request->is('login', 'two-factor-challenge')) {
            $request->session()->forget('url.intended');
        }

        $response = $next($request);
        $updatedIdentity = $request->user()?->getAuthIdentifier();
        if ($identity !== $updatedIdentity) {
            Inertia::clearHistory();
            $request->session()->put('history_identity', $updatedIdentity);
        }
        $response->headers->set('Cache-Control', 'no-store, private, max-age=0, must-revalidate');
        $response->headers->set('Pragma', 'no-cache');

        return $response;
    }
}
