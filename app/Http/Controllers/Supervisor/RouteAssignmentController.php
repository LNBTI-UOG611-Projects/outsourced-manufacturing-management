<?php

namespace App\Http\Controllers\Supervisor;

use App\Distribution\OpenRouteServiceDirections;
use App\Distribution\OpenRouteServiceOptimization;
use App\Distribution\RoadPreviewUnavailable;
use App\Distribution\RouteOptimizationEvidence;
use App\Distribution\SupervisorRoutePlanning;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class RouteAssignmentController extends Controller
{
    public function __construct(private readonly SupervisorRoutePlanning $planning) {}

    public function index(Request $request): Response|JsonResponse
    {
        $data = $this->planning->index($request);

        return ($request->expectsJson() && $request->header('X-IOMDMS-Planning') === 'guided') ? response()->json($data) : Inertia::render('supervisor/route-assignment', $data);
    }

    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $assignment = $this->planning->create($request);
        if (($request->expectsJson() && $request->header('X-IOMDMS-Planning') === 'guided')) {
            return response()->json(['assignment_id' => $assignment], 201);
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Route and scheduled assignment created.']);

        return to_route('supervisor.route-assignment.index');
    }

    public function saveUpcoming(Request $request): JsonResponse
    {
        return response()->json(['assignment_ids' => $this->planning->saveUpcomingRoutes($request)], 201)
            ->header('Cache-Control', 'private, no-store');
    }

    public function edit(Request $request, string $assignment): JsonResponse
    {
        return response()->json($this->planning->editContext($request, $assignment));
    }

    public function update(Request $request, string $assignment): JsonResponse
    {
        return response()->json(['assignment_id' => $this->planning->update($request, $assignment)]);
    }

    public function approval(Request $request, string $assignment): JsonResponse
    {
        return response()->json($this->planning->approvalContext($request, $assignment))->header('Cache-Control', 'private, no-store');
    }

    public function assignNets(Request $request, string $assignment): JsonResponse
    {
        $this->planning->assignApprovalNets($request, $assignment);

        return response()->json(['assignment_id' => $assignment]);
    }

    public function approve(Request $request, string $assignment): RedirectResponse|JsonResponse
    {
        $this->planning->transition($request, $assignment, 'approve');
        if ($request->expectsJson() && $request->header('X-IOMDMS-Planning') === 'guided') {
            return response()->json(['assignment_id' => $assignment]);
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Route approved.']);

        return back();
    }

    public function cancel(Request $request, string $assignment): RedirectResponse
    {
        $this->planning->transition($request, $assignment, 'cancel');
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Route cancelled.']);

        return back();
    }

    public function show(Request $request, string $assignment): JsonResponse
    {
        return response()->json($this->planning->show($request, $assignment))->header('Cache-Control', 'private, no-store');
    }

    public function nameSuggestion(Request $request): JsonResponse
    {
        return response()->json($this->planning->nameSuggestion($request))->header('Cache-Control', 'private, no-store');
    }

    public function preview(Request $request, OpenRouteServiceDirections $directions): JsonResponse
    {
        $points = $this->planning->roadWaypoints($request);
        try {
            $result = $directions->preview($points);
            app(RouteOptimizationEvidence::class)->rememberPreview(array_values(array_map(strtolower(...), $request->input('worker_ids'))), $points, $result);

            return response()->json($result)->header('Cache-Control', 'private, no-store');
        } catch (RoadPreviewUnavailable $exception) {
            $response = response()->json(['message' => $exception->getMessage()], $exception->status)->header('Cache-Control', 'private, no-store');
            if ($exception->retryAfter !== null) {
                $response->header('Retry-After', (string) $exception->retryAfter);
            }

            return $response;
        }
    }

    public function optimize(Request $request, OpenRouteServiceOptimization $optimization): JsonResponse
    {
        $request->validate(['assignment_id' => ['prohibited'], 'editing_assignment_id' => ['nullable', 'uuid'], 'worker_ids' => ['required', 'array', 'min:2', 'max:20']]);
        $points = $this->planning->roadWaypoints($request);
        $ids = array_values(array_map(strtolower(...), $request->input('worker_ids')));
        try {
            $result = $optimization->suggest($ids, $points);
            app(RouteOptimizationEvidence::class)->remember($ids, $points, $result);

            return response()->json($result)->header('Cache-Control', 'private, no-store');
        } catch (RoadPreviewUnavailable $exception) {
            $response = response()->json(['message' => $exception->getMessage()], $exception->status)->header('Cache-Control', 'private, no-store');
            if ($exception->retryAfter !== null) {
                $response->header('Retry-After', (string) $exception->retryAfter);
            }

            return $response;
        }
    }

    public function optimizeWeekly(Request $request, OpenRouteServiceOptimization $optimization): JsonResponse
    {
        try {
            return response()->json($this->planning->suggestWeeklyRoutes($request, $optimization))->header('Cache-Control', 'private, no-store');
        } catch (RoadPreviewUnavailable $exception) {
            $response = response()->json(['message' => $exception->getMessage()], $exception->status)->header('Cache-Control', 'private, no-store');
            if ($exception->retryAfter !== null) {
                $response->header('Retry-After', (string) $exception->retryAfter);
            }

            return $response;
        }
    }
}
