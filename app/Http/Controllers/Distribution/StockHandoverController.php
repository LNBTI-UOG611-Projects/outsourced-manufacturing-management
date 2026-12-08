<?php

namespace App\Http\Controllers\Distribution;

use App\Distribution\RouteExecution;
use App\Distribution\StockHandover;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnableStockHandover;
use App\Manufacturing\ProductionMonitoring;
use App\Manufacturing\WorkerItemCustody;
use App\Models\Stock;
use App\Models\User;
use App\UserRole;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class StockHandoverController extends Controller
{
    public function __construct(
        private readonly RouteExecution $routes,
        private readonly StockHandover $handover,
        private readonly WorkerItemCustody $custody,
        private readonly ProductionMonitoring $monitoring,
    ) {}

    public function index(Request $request): Response
    {
        $user = $this->user($request);
        $role = $user->supportedRole();
        $supervisor = $role === UserRole::Supervisor;
        $validator = Validator::make($request->query(), [
            'assignment' => ['nullable', 'uuid'],
            'stock' => ['nullable', 'uuid'],
            'batch_page' => ['nullable', 'integer', 'between:1,1000000'],
            'page' => ['nullable', 'integer', 'between:1,1000000'],
        ]);
        abort_if($validator->fails(), 404);
        $selection = $validator->validated();
        $data = $this->monitoring->snapshot(function () use ($user, $role, $supervisor, $selection): array {
            $scope = $supervisor ? $this->monitoring->scope($user->user_id, $role) : null;
            abort_unless($supervisor ? $scope['access'] && $scope['zoneId'] !== null : $this->routes->activeStaff($user->user_id, $role), 403);
            $today = CarbonImmutable::today(Stock::BUSINESS_TIMEZONE)->toDateString();
            $base = DB::table('iomdms.route_assignments as a')
                ->join('iomdms.routes as r', 'r.route_id', '=', 'a.route_id')
                ->join('iomdms.system_users as driver', 'driver.user_id', '=', 'a.delivery_staff_id')
                ->join('iomdms.vehicles as vehicle', 'vehicle.vehicle_id', '=', 'a.vehicle_id')
                ->where('r.status', 'approved')
                ->select('a.assign_id', 'a.route_id', 'a.delivery_staff_id', 'a.schedule_date', 'a.started_at', 'a.finished_at', 'a.status',
                    'r.route_name', 'r.zone_id', 'driver.name as driver_name', 'vehicle.owner_delivery_staff_id');
            if ($role === UserRole::Driver) {
                $base->where('a.delivery_staff_id', $user->user_id);
            }
            if ($supervisor) {
                $base->where('r.zone_id', $scope['zoneId'])
                    ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('iomdms.route_stops as stop')
                        ->join('iomdms.outside_workers as worker', 'worker.user_id', '=', 'stop.outside_worker_id')
                        ->whereColumn('stop.route_id', 'r.route_id')->whereColumn('worker.zone_id', '<>', 'r.zone_id'));
            }
            $options = (clone $base)->orderByRaw("CASE WHEN a.status = 'in_progress' AND a.schedule_date = ? THEN 0 ELSE 1 END", [$today])
                ->orderByDesc('a.schedule_date')->orderBy('a.assign_id')->limit(30)->get();
            $assignment = isset($selection['assignment'])
                ? (clone $base)->where('a.assign_id', $selection['assignment'])->firstOrFail()
                : $options->firstWhere('schedule_date', $today);
            if ($assignment === null) {
                return ['assignments' => $options, 'assignment' => null];
            }
            $stops = $this->routes->stops($assignment->assign_id, $assignment->route_id)->get();
            $next = $this->routes->next($stops);
            $workerIds = $stops->where('zone_id', $assignment->zone_id)->pluck('outside_worker_id');
            $active = $assignment->status === 'in_progress' && $assignment->schedule_date === $today
                && $assignment->started_at !== null && $assignment->finished_at === null
                && CarbonImmutable::parse($assignment->started_at)->lessThanOrEqualTo(CarbonImmutable::now())
                && $assignment->owner_delivery_staff_id === $assignment->delivery_staff_id && $this->routes->activeStaff($assignment->delivery_staff_id, UserRole::Driver)
                && $stops->isNotEmpty() && ! $stops->contains(fn ($stop) => $stop->stop_sequence === null || $stop->zone_id !== $assignment->zone_id)
                && $stops->where('status', 'arrived')->count() <= 1
                && ! DB::table('iomdms.route_assignments')->where('delivery_staff_id', $assignment->delivery_staff_id)
                    ->where('status', 'in_progress')->where('assign_id', '<>', $assignment->assign_id)->exists();

            $recent = DB::table('iomdms.stock_handovers as h')->where('route_assignment_id', $assignment->assign_id)
                ->when($supervisor, fn ($query) => $query->whereIn('h.stock_id', DB::table('iomdms.stocks')->whereIn('outside_worker_id', $workerIds)->select('stock_id')))
                ->whereIn('h.type', ['company_to_driver', 'driver_to_worker'])->orderByDesc('handover_date')->orderBy('h.handover_id')->limit(20)
                ->get(['handover_id', 'stock_id', 'type', 'status', 'handover_date']);
            $batches = DB::table('iomdms.stocks as s')->join('iomdms.system_users as worker', 'worker.user_id', '=', 's.outside_worker_id')
                ->where('s.status', '<>', 'cancelled')->whereIn('s.outside_worker_id', $workerIds)
                ->whereExists(fn ($q) => $q->selectRaw('1')->from('iomdms.stock_items as i')->whereColumn('i.stock_id', 's.stock_id'));
            if (isset($selection['stock'])) {
                $selected = (clone $batches)->where('s.stock_id', $selection['stock'])->firstOrFail(['s.stock_id', 's.outside_worker_id', 's.week_start_date', 'worker.name as worker_name']);
            } else {
                $selected = null;
            }
            $batchPage = $batches->orderByDesc('s.week_start_date')->orderBy('s.stock_id')->paginate(15, [
                's.stock_id', 's.outside_worker_id', 's.week_start_date', 'worker.name as worker_name',
            ], 'batch_page');
            $batchPage->appends(['assignment' => $assignment->assign_id]);

            $items = null;
            $stop = $selected ? $stops->firstWhere('outside_worker_id', $selected->outside_worker_id) : null;
            if ($selected) {
                $items = DB::table('iomdms.stock_items as i')->join('iomdms.net_types as type', 'type.net_type_id', '=', 'i.net_type_id')
                    ->where('i.stock_id', $selected->stock_id)->orderBy('i.unique_net_no')->paginate(20, ['i.*', 'type.type_name']);
                foreach ($items as $row) {
                    $row->outside_worker_id = $selected->outside_worker_id;
                }
                $evidence = $this->custody->evidence($items->items());
                $items->through(function ($row) use ($assignment, $evidence, $active, $role, $stop): array {
                    $state = $evidence[$row->item_id];
                    $held = $state['holder'] === $assignment->delivery_staff_id && $state['deliveredAt'] === null && $state['dispatchedAt'] !== null;
                    $valid = $state['state'] !== 'needs_review' && ! $state['hasUnscopedTransfer'] && $row->status === 'planned'
                        && (int) $row->progress_percent === 0 && $row->monthly_earning_id === null;
                    $eligible = $active && $valid && match ($role) {
                        UserRole::Supervisor => $state['holder'] === null && in_array($stop?->status, ['pending', 'arrived'], true),
                        UserRole::Driver => $held && $state['dispatchAssignment'] === $assignment->assign_id && $stop?->status === 'arrived',
                        default => false,
                    };

                    return ['item_id' => $row->item_id, 'net' => $row->unique_net_no, 'type' => $row->type_name, 'eligible' => $eligible,
                        'custody' => match (true) {
                            $state['state'] === 'needs_review', $state['hasUnscopedTransfer'] => 'Needs review',
                            $state['deliveredAt'] !== null => 'Delivered',
                            $held && $state['dispatchAssignment'] === $assignment->assign_id => 'Held by driver',
                            $state['dispatchedAt'] !== null => 'Dispatched on another assignment',
                            default => 'Awaiting dispatch',
                        }];
                })->appends(['assignment' => $assignment->assign_id, 'stock' => $selected->stock_id]);
            }

            // Outstanding custody is independent of the visit's terminal state.
            $outstanding = [];
            DB::table('iomdms.stock_items as i')->join('iomdms.stocks as s', 's.stock_id', '=', 'i.stock_id')
                ->when($supervisor, fn ($query) => $query->whereIn('s.outside_worker_id', $workerIds))
                ->whereExists(fn ($q) => $q->selectRaw('1')->from('iomdms.stock_handover_items as line')
                    ->join('iomdms.stock_handovers as h', 'h.handover_id', '=', 'line.handover_id')
                    ->whereColumn('line.stock_item_id', 'i.item_id')->where('h.route_assignment_id', $assignment->assign_id)
                    ->where('h.type', 'company_to_driver')->where('line.outcome', 'transferred'))
                ->select('i.item_id', 'i.unique_net_no', 'i.stock_id', 'i.completed_at', 's.outside_worker_id', 's.week_start_date')
                ->chunkById(100, function ($rows) use (&$outstanding, $assignment): void {
                    $states = $this->custody->evidence($rows);
                    foreach ($rows as $row) {
                        $state = $states[$row->item_id];
                        if ($state['state'] !== 'needs_review' && $state['holder'] === $assignment->delivery_staff_id && $state['deliveredAt'] === null) {
                            $entry = $outstanding[$row->stock_id] ?? ['count' => 0, 'week' => $row->week_start_date, 'examples' => []];
                            $entry['count']++;
                            if (count($entry['examples']) < 4) {
                                $entry['examples'][] = $row->unique_net_no;
                            }
                            $outstanding[$row->stock_id] = $entry;
                        }
                    }
                }, 'i.item_id', 'item_id');

            return ['assignments' => $options, 'assignment' => $assignment, 'stops' => $stops, 'next' => $next?->stop_id,
                'batches' => $batchPage, 'selected' => $selected, 'items' => $items, 'selectedStop' => $stop, 'recent' => $recent,
                'outstanding' => array_sum(array_column($outstanding, 'count')), 'heldBatches' => array_slice($outstanding, 0, 20, true), 'active' => $active];
        });

        $page = match ($role) {
            UserRole::Manager => 'manager/stock-dispatch',
            UserRole::Supervisor => 'supervisor/stock-dispatch',
            default => 'driver/stock-route',
        };

        return Inertia::render($page, $data + ['enabled' => $role !== UserRole::Manager && EnableStockHandover::enabled()]);
    }

    public function visit(Request $request, string $assignmentId, string $stopId, string $action): JsonResponse|RedirectResponse
    {
        $data = $this->payload($request, ['confirmed' => ['required', 'accepted'], 'reason' => [
            $action === 'skip' ? 'required' : 'nullable', 'string', 'max:2000', 'regex:/[^\s]/u',
        ]]);
        $navigation = Validator::make($request->query(), ['stock' => ['nullable', 'uuid']])->validate();
        $result = $this->handover->visit($this->user($request)->user_id, $assignmentId, $stopId, $action, $data['reason'] ?? null);

        return $this->respond($request, $result, $assignmentId, $navigation['stock'] ?? null);
    }

    public function dispatch(Request $request, string $assignmentId): JsonResponse|RedirectResponse
    {
        return $this->transfer($request, $assignmentId, null);
    }

    public function delivery(Request $request, string $assignmentId, string $visitId): JsonResponse|RedirectResponse
    {
        return $this->transfer($request, $assignmentId, $visitId);
    }

    private function transfer(Request $request, string $assignmentId, ?string $visitId): JsonResponse|RedirectResponse
    {
        $data = $this->payload($request, [
            'confirmed' => ['required', 'accepted'], 'stock_id' => ['required', 'uuid'], 'submission_id' => ['required', 'uuid'],
            'reason' => ['nullable', 'string', 'max:2000', 'regex:/[^\s]/u'],
            'items' => ['required', 'array', 'list', 'min:1', 'max:'.Stock::MAX_PLANNED_QUANTITY],
            'items.*' => ['required', 'array:item_id,outcome'], 'items.*.item_id' => ['required', 'uuid', 'distinct:ignore_case'],
            'items.*.outcome' => ['required', Rule::in(['transferred', 'not_transferred'])],
        ]);
        $outcomes = [];
        foreach ($data['items'] as $item) {
            $outcomes[strtolower($item['item_id'])] = $item['outcome'];
        }
        $result = $this->handover->transfer($this->user($request)->user_id, $assignmentId, $visitId, strtolower($data['stock_id']),
            strtolower($data['submission_id']), $outcomes, $data['reason'] ?? null);

        return $this->respond($request, $result, $assignmentId, $data['stock_id']);
    }

    /**
     * @param  array<string, list<mixed>>  $rules
     * @return array<string, mixed>
     */
    private function payload(Request $request, array $rules): array
    {
        $body = $request->isJson() ? $request->json()->all() : $request->request->all();
        if (array_diff_key($body, $rules) !== []) {
            throw ValidationException::withMessages(['operation' => 'The request contains unexpected fields.']);
        }

        return Validator::make($body, $rules)->validate();
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && in_array($user->supportedRole(), [UserRole::Driver, UserRole::Supervisor, UserRole::Manager], true), 403);

        return $user;
    }

    /** @param array{id: string, status: string, saved: bool} $result */
    private function respond(Request $request, array $result, string $assignmentId, ?string $stock = null): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            return response()->json($result);
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => $result['saved'] ? 'Operation recorded.' : 'This operation was already recorded.']);

        return to_route($this->user($request)->supportedRole() === UserRole::Supervisor ? 'supervisor.stock-dispatch.index' : 'driver.stock-route.index',
            array_filter(['assignment' => $assignmentId, 'stock' => $stock]));
    }
}
