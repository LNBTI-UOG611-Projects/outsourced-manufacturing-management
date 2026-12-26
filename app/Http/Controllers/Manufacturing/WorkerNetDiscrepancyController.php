<?php

namespace App\Http\Controllers\Manufacturing;

use App\Http\Controllers\Controller;
use App\Manufacturing\NetDiscrepancies;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

final class WorkerNetDiscrepancyController extends Controller
{
    public function store(Request $request, string $itemId, NetDiscrepancies $discrepancies): JsonResponse|RedirectResponse
    {
        if (array_diff(array_keys($request->except('_token')), ['submission_id', 'description']) !== []) {
            throw ValidationException::withMessages(['discrepancy' => 'Unexpected fields in the defect report.']);
        }
        $data = $request->validate(['submission_id' => ['required', 'uuid'], 'description' => ['required', 'string', 'min:10', 'max:2000']]);
        $saved = $discrepancies->workerReport($request, $itemId, $data['submission_id'], $data['description']);

        if ($request->expectsJson()) {
            return response()->json(['saved' => $saved, 'status' => 'open'], $saved ? 201 : 200);
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Problem reported. Awaiting Supervisor Inspection.']);

        return back();
    }
}
