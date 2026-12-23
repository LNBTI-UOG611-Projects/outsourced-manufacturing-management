<?php

namespace App\Http\Controllers\Distribution;

use App\Distribution\ReceiverVerification;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

class StockReceiptController extends Controller
{
    public function __construct(private readonly ReceiverVerification $receipts) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json(['offers' => $this->receipts->pending($request)])->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, string $handover): JsonResponse
    {
        return response()->json($this->receipts->details($request, $handover))->header('Cache-Control', 'private, no-store');
    }

    public function confirm(Request $request, string $handover): RedirectResponse
    {
        $result = $this->receipts->confirm($request, $handover);
        Inertia::flash('toast', ['type' => 'success', 'message' => $result['saved'] ? 'Receipt verified. Only the NETs you confirmed changed custody.' : 'This receipt was already confirmed.']);

        return back();
    }
}
