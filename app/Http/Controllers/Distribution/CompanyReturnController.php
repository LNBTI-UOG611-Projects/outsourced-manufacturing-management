<?php

namespace App\Http\Controllers\Distribution;

use App\Distribution\CompanyStockReturn;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

final class CompanyReturnController extends Controller
{
    public function arrival(Request $request, string $assignment): RedirectResponse
    {
        app(CompanyStockReturn::class)->confirmArrival($request, $assignment);

        return back();
    }

    public function simulateArrival(Request $request, string $assignment): RedirectResponse
    {
        app(CompanyStockReturn::class)->confirmArrival($request, $assignment, simulate: true);

        return back();
    }

    public function offer(Request $request, string $assignment, string $stock): RedirectResponse
    {
        app(CompanyStockReturn::class)->offer($request, $assignment, $stock);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Return offered. Awaiting independent Supervisor receipt.']);

        return back();
    }
}
