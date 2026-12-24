<?php

namespace App\Http\Controllers\Distribution;

use App\Actions\StaffOnboarding;
use App\Distribution\CollectionWindow;
use App\Distribution\DriverHandovers;
use App\Distribution\DriverStopArrival;
use App\Distribution\OutstandingCustody;
use App\Distribution\ReceiverVerification;
use App\Distribution\RouteExecution;
use App\Distribution\StockHandover;
use App\Distribution\SupervisorStockCustody;
use App\Distribution\TransferEligibility;
use App\Distribution\TransferOperation;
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
        private readonly OutstandingCustody $outstanding,
        private readonly ProductionMonitoring $monitoring,
    ) {}

    public function index(Request $request): Response|RedirectResponse
    {
        if ($this->user($request)->supportedRole() === UserRole::Driver) {
            return Inertia::render('driver/stock-route', app(DriverHandovers::class)->index($request));
        }
        if ($this->user($request)->supportedRole() === UserRole::Supervisor) {
            $selection = $request->validate(['assignment' => ['nullable', 'uuid'], 'stock' => ['nullable', 'uuid']]);
            $custody = app(SupervisorStockCustody::class);
            $actor = $custody->actor($request);
            if (isset($selection['assignment'])) {
                $assignment = $custody->assignment($actor, $selection['assignment']);
                if (isset($selection['stock'])) {
                    abort_unless(DB::table('iomdms.stocks as s')->join('iomdms.outside_workers as worker', 'worker.user_id', '=', 's.outside_worker_id')
                        ->where('s.stock_id', $selection['stock'])->where('worker.zone_id', $assignment->zone_id)
                        ->whereIn('s.outside_worker_id', DB::table('iomdms.route_stops')->where('route_id', $assignment->route_id)->select('outside_worker_id'))->exists(), 404);
                }
            } else {
                abort_if(isset($selection['stock']), 404);
            }

            return to_route('supervisor.stock-custody.index', array_filter(['assignment' => $selection['assignment'] ?? null, 'search' => $selection['stock'] ?? null]));
        }

        return $this->workspace($request);
    }

    private function workspace(Request $request): Response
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
            $workerIds = $stops->where('zone_id', $assignment->zone_id)->map(fn ($stop) => (string) $stop->outside_worker_id);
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
                ->orderByDesc('handover_date')->orderBy('h.handover_id')->limit(20)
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
            $window = null;
            $stop = $selected ? $stops->firstWhere('outside_worker_id', $selected->outside_worker_id) : null;
            if ($selected) {
                $now = CarbonImmutable::now();
                $window = CollectionWindow::state($selected->stock_id, $selected->week_start_date, $assignment->assign_id, $now);
                $items = DB::table('iomdms.stock_items as i')->join('iomdms.net_types as type', 'type.net_type_id', '=', 'i.net_type_id')
                    ->where('i.stock_id', $selected->stock_id)->orderBy('i.unique_net_no')->paginate(20, ['i.*', 'type.type_name']);
                foreach ($items as $row) {
                    $row->outside_worker_id = $selected->outside_worker_id;
                }
                $evidence = $this->custody->evidence($items->items());
                $items->through(function ($row) use ($assignment, $evidence, $active, $role, $stop, $window, $next, $now): array {
                    $state = $evidence[$row->item_id];
                    $operations = [];
                    foreach (TransferOperation::cases() as $operation) {
                        if (in_array($operation, [TransferOperation::Collect, TransferOperation::Receive], true) && ! EnableStockHandover::enabled()) {
                            continue;
                        }
                        $open = match ($operation) {
                            TransferOperation::Receive => $next === null,
                            TransferOperation::Dispatch, TransferOperation::Continue => in_array($stop?->status, ['pending', 'arrived'], true),
                            TransferOperation::Deliver => $stop?->status === 'arrived',
                            TransferOperation::Collect => $stop?->status === 'arrived' && in_array($window, ['due', 'overdue', 'early'], true),
                        };
                        if ($active && $open && $role === $operation->role()) {
                            $snapshot = TransferEligibility::snapshot($operation, $row, $state, $assignment->assign_id, $assignment->delivery_staff_id, $now);
                            if ($snapshot !== null) {
                                $operations[$operation->value] = $snapshot['classification'];
                            }
                        }
                    }

                    return ['item_id' => $row->item_id, 'net' => $row->unique_net_no, 'type' => $row->type_name,
                        'eligible' => $operations !== [], 'operations' => (object) $operations, 'status' => $row->status, 'progress' => (int) $row->progress_percent,
                        'classification' => $state['receiptClass'] ?? $state['collectionClass'] ?? $state['dispatchClass'],
                        'last_collection_outcome' => $state['latestCollectionOutcome'],
                        'custody' => match (true) {
                            $state['state'] === 'needs_review', $state['hasUnscopedTransfer'] => 'Needs review',
                            $state['holderKind'] === 'worker' => 'With worker',
                            $state['holderKind'] === 'company' => 'With company',
                            $state['holderKind'] === 'driver' => $state['holdingAssignment'] === $assignment->assign_id ? 'Held by driver' : 'With another assignment',
                            default => 'Awaiting dispatch',
                        }];
                })->appends(['assignment' => $assignment->assign_id, 'stock' => $selected->stock_id]);
            }

            $outstanding = $this->outstanding->forAssignment($assignment->assign_id, $supervisor ? array_values($workerIds->all()) : null);

            return ['assignments' => $options, 'assignment' => $assignment, 'stops' => $stops, 'next' => $next?->stop_id,
                'batches' => $batchPage, 'selected' => $selected, 'items' => $items?->toArray(), 'selectedStop' => $stop, 'recent' => $recent, 'window' => $window,
                'outstanding' => array_sum(array_column($outstanding, 'count')), 'heldBatches' => array_slice($outstanding, 0, 20, true), 'active' => $active];
        });

        $page = match ($role) {
            UserRole::Manager => 'manager/stock-dispatch',
            UserRole::Supervisor => 'supervisor/stock-dispatch',
            default => 'driver/stock-route',
        };

        return Inertia::render($page, $data + [
            ...($role === UserRole::Driver ? ['pendingStockReceipts' => fn (): array => StaffOnboarding::ready($request->user(), 'completed')
                ? app(ReceiverVerification::class)->pending($request) : []] : []),
            'enabled' => $role === UserRole::Driver || ($role !== UserRole::Manager && EnableStockHandover::enabled()),
        ]);
    }

    public function visit(Request $request, string $assignmentId, string $stopId, string $action): JsonResponse|RedirectResponse
    {
        if ($action === 'arrive') {
            $result = app(DriverStopArrival::class)->confirm($request, $assignmentId, $stopId);

            return $request->expectsJson() ? response()->json($result, $result['saved'] ? 201 : 200)
                : to_route('driver.stock-route.index', array_filter(['assignment' => $assignmentId, 'week' => 'all', 'stock' => $result['stock']]));
        }
        $data = $this->payload($request, ['confirmed' => ['required', 'accepted'], 'reason' => [
            $action === 'skip' ? 'required' : 'nullable', 'string', 'max:2000', 'regex:/[^\s]/u',
        ]]);
        $navigation = Validator::make($request->query(), ['stock' => ['nullable', 'uuid']])->validate();
        $result = $this->handover->visit($this->user($request)->user_id, $assignmentId, $stopId, $action, $data['reason'] ?? null);

        return $this->respond($request, $result, $assignmentId, $navigation['stock'] ?? null);
    }

    public function dispatch(Request $request, string $assignmentId): JsonResponse|RedirectResponse
    {
        return $this->transfer($request, $assignmentId, null, TransferOperation::Dispatch);
    }

    public function delivery(Request $request, string $assignmentId, string $visitId): JsonResponse|RedirectResponse
    {
        return $this->transfer($request, $assignmentId, $visitId, TransferOperation::Deliver);
    }

    public function collection(Request $request, string $assignmentId, string $visitId): JsonResponse|RedirectResponse
    {
        return $this->transfer($request, $assignmentId, $visitId, TransferOperation::Collect);
    }

    public function receipt(Request $request, string $assignmentId): JsonResponse|RedirectResponse
    {
        return $this->transfer($request, $assignmentId, null, TransferOperation::Receive);
    }

    public function continuation(Request $request, string $assignmentId): JsonResponse|RedirectResponse
    {
        return $this->transfer($request, $assignmentId, null, TransferOperation::Continue);
    }

    public function collectionWindow(Request $request, string $assignmentId): JsonResponse|RedirectResponse
    {
        $data = $this->payload($request, [
            'confirmed' => ['required', 'accepted'], 'stock_id' => ['required', 'uuid'],
            'kind' => ['required', Rule::in(['early', 'extension'])], 'until' => ['nullable', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'max:2000', 'regex:/[^\s]/u'],
        ]);
        $result = $this->handover->authorizeCollection($this->user($request)->user_id, $assignmentId, strtolower($data['stock_id']),
            $data['kind'], $data['until'] ?? null, $data['reason']);

        return $this->respond($request, $result, $assignmentId, $data['stock_id']);
    }

    private function transfer(Request $request, string $assignmentId, ?string $visitId, TransferOperation $operation): JsonResponse|RedirectResponse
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
            strtolower($data['submission_id']), $outcomes, $data['reason'] ?? null, $operation, $request);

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

        if ($this->user($request)->supportedRole() === UserRole::Driver && $request->query('workspace') === 'handovers') {
            $navigation = Validator::make($request->query(), [
                'week' => ['nullable', Rule::in(['current', 'upcoming', 'previous', 'all'])], 'week_start' => ['nullable', 'date_format:Y-m-d'],
                'direction' => ['nullable', Rule::in(['receive', 'deliver'])], 'search' => ['nullable', 'string', 'max:180'],
                'page' => ['nullable', 'integer', 'between:1,1000000'], 'assignment' => ['nullable', 'uuid'], 'stock' => ['nullable', 'uuid'],
            ])->validate();

            return to_route('driver.stock-route.index', array_filter($navigation));
        }

        return to_route($this->user($request)->supportedRole() === UserRole::Supervisor ? 'supervisor.stock-custody.index' : 'driver.stock-route.index',
            array_filter(['assignment' => $assignmentId, 'stock' => $stock]));
    }
}
