<?php

namespace App\Http\Middleware;

use App\Manufacturing\ProductionMonitoring;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnableManufacturingVerification
{
    public static function enabled(): bool
    {
        return config('manufacturing.verification') === true && app()->environment('local', 'testing');
    }

    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(self::enabled(), 404);
        abort_unless(app(ProductionMonitoring::class)->hasDiscrepancySchema(), 503, 'Manufacturing verification requires the discrepancy migration.');

        return $next($request);
    }
}
