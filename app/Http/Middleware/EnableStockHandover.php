<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnableStockHandover
{
    public static function enabled(): bool
    {
        return config('manufacturing.stock_handover') === true && app()->environment('local', 'testing');
    }

    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(self::enabled(), 404);

        return $next($request);
    }
}
