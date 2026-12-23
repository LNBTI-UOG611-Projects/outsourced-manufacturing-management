<?php

namespace App\Http\Controllers\Supervisor;

use App\Distribution\StockHandover;
use App\Distribution\SupervisorStockCustody;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class StockCustodyController extends Controller
{
    public function __construct(private readonly SupervisorStockCustody $custody, private readonly StockHandover $handover) {}

    public function index(Request $request): Response
    {
        return Inertia::render('supervisor/stock-custody', $this->custody->index($request));
    }

    public function details(Request $request, string $assignment, string $stock): JsonResponse
    {
        return response()->json($this->custody->details($request, $assignment, $stock))->header('Cache-Control', 'private, no-store');
    }

    public function issue(Request $request, string $assignment, string $stock): RedirectResponse
    {
        $result = $this->handover->issueBeforeJourney($request, $assignment, $stock);
        Inertia::flash('toast', ['type' => 'success', 'message' => $result['saved'] ? 'NETs offered. Awaiting Driver verification; custody has not transferred.' : 'This offer was already recorded.']);

        return back();
    }
}
