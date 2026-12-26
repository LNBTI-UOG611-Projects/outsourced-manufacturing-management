<?php

namespace App\Http\Controllers\Distribution;

use App\Distribution\PreviousStockCollection;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

final class WorkerCollectionController extends Controller
{
    public function store(Request $request, string $assignment, string $stock): RedirectResponse
    {
        app(PreviousStockCollection::class)->offer($request, $assignment, $stock);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Collection offered. Awaiting independent Driver verification.']);

        return back();
    }
}
