<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnableWorkerManufacturingProgress
{
    public static function enabled(): bool
    {
        return config('manufacturing.worker_progress') === true && app()->environment('local', 'testing');
    }

    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(self::enabled(), 404);

        return $next($request);
    }
}
