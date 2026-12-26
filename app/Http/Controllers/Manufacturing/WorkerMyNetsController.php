<?php

namespace App\Http\Controllers\Manufacturing;

use App\Actions\StaffOnboarding;
use App\Distribution\ReceiverVerification;
use App\Http\Controllers\Controller;
use App\Manufacturing\ProductionMonitoring;
use App\Manufacturing\RecordWorkerProgress;
use App\Manufacturing\WorkerMyNets;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class WorkerMyNetsController extends Controller
{
    public function index(Request $request, WorkerMyNets $nets, ProductionMonitoring $monitoring): Response
    {
        return Inertia::render('worker/my-nets', $monitoring->snapshot(fn (): array => $nets->read($request)));
    }

    public function dashboard(Request $request, WorkerMyNets $nets, ProductionMonitoring $monitoring): Response
    {
        return Inertia::render('worker/dashboard', [
            'pendingStockReceipts' => fn (): array => StaffOnboarding::ready($request->user(), 'completed') ? app(ReceiverVerification::class)->pending($request) : [],
            'manufacturingSummary' => fn (): array => StaffOnboarding::ready($request->user(), 'completed') ? $monitoring->snapshot(fn (): array => $nets->read($request, summaryOnly: true)) : [],
        ]);
    }

    public function save(Request $request, string $itemId, RecordWorkerProgress $progress): JsonResponse|RedirectResponse
    {
        return $this->persist($request, $itemId, $progress, false);
    }

    public function complete(Request $request, string $itemId, RecordWorkerProgress $progress): JsonResponse|RedirectResponse
    {
        return $this->persist($request, $itemId, $progress, true);
    }

    private function persist(Request $request, string $item, RecordWorkerProgress $progress, bool $complete): JsonResponse|RedirectResponse
    {
        $rules = ['submission_id' => ['required', 'uuid'], 'expected_revision' => ['required', 'integer', 'min:0'], 'expected_progress_percent' => ['required', 'integer', 'between:0,100'], 'confirmed' => ['sometimes', 'boolean']];
        if (! $complete) {
            $rules['sections'] = ['required', 'array:top,left,back,right,bottom'];
            foreach (RecordWorkerProgress::SECTION_KEYS as $key) {
                $rules['sections.'.$key] = ['required', 'integer', 'in:0,100'];
            }
        }
        if (array_diff(array_keys($request->except('_token')), ['submission_id', 'expected_revision', 'expected_progress_percent', 'confirmed', ...($complete ? [] : ['sections'])]) !== []) {
            throw ValidationException::withMessages(['progress' => 'Unexpected fields in the manufacturing request.']);
        }
        $data = $request->validate($rules);
        $values = [];
        foreach (RecordWorkerProgress::SECTION_KEYS as $key) {
            $values[$key] = $complete ? 100 : (int) $data['sections'][$key];
        }
        $saved = $progress->recordSections($request->user()->getAuthIdentifier(), $item, $values, (int) $data['expected_revision'], (int) $data['expected_progress_percent'], strtolower($data['submission_id']), $request->boolean('confirmed'));
        if ($request->expectsJson()) {
            return response()->json(['saved' => $saved]);
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => $complete || array_sum($values) === 500 ? 'Manufacturing completed. Awaiting Driver collection.' : 'Manufacturing progress saved.']);

        return back();
    }
}
