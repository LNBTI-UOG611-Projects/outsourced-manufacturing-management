<?php

namespace App\Http\Controllers\Manufacturing;

use App\Accounts\SupervisorStaffAccess;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnableWeeklyStockAllocation;
use App\Http\Requests\Manufacturing\AllocateWeeklyStockRequest;
use App\Http\Requests\Manufacturing\StoreWeeklyStockRequest;
use App\Manufacturing\GenerateStockItems;
use App\Manufacturing\StockAllocationOptions;
use App\Manufacturing\StockItemNumberUnavailable;
use App\Manufacturing\WeeklyStockWorkforce;
use App\Models\Stock;
use App\Models\User;
use App\StockStatus;
use App\UserRole;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use LogicException;

class WeeklyStockController extends Controller
{
    public function __construct(
        private readonly WeeklyStockWorkforce $workforce,
        private readonly StockAllocationOptions $options,
    ) {}

    public function index(Request $request): Response
    {
        return Inertia::render('supervisor/weekly-stock/index', $this->readSnapshot(fn () => $this->listing($request)));
    }

    public function items(Request $request, string $stockId): Response|RedirectResponse
    {
        if ($this->isDeliveryPlan($request, $stockId)) {
            return to_route('supervisor.stock-assignment.index');
        }

        return Inertia::render('supervisor/weekly-stock/items', $this->readSnapshot(fn () => $this->itemDetails($request, $stockId)));
    }

    public function allocationOptions(Request $request, string $stockId): JsonResponse|Response|RedirectResponse
    {
        if ($this->isDeliveryPlan($request, $stockId)) {
            return to_route('supervisor.stock-assignment.index');
        }
        $supervisor = $this->supervisor($request);
        [$return, $back] = $this->returnContext($request);

        $props = $this->readSnapshot(fn () => [
            ...$this->options->forStock($supervisor, $stockId),
            'backUrl' => route('supervisor.weekly-stock.index', $back),
            'returnContext' => $return,
        ]);

        return $request->expectsJson()
            ? response()->json($props)
            : Inertia::render('supervisor/weekly-stock/allocate', $props);
    }

    public function allocationAlternatives(Request $request, string $stockId, StockAllocationOptions $options): JsonResponse
    {
        $supervisor = $this->supervisor($request);
        // This advisory lookup is a read-only operation even when the caller sends a JSON body.
        $data = $request->validate([
            'scope' => ['required', 'in:single_type,full_allocation'],
            ...AllocateWeeklyStockRequest::lineRules(),
        ]);

        return response()->json($this->readSnapshot(fn () => $options->alternatives(
            $supervisor, $stockId, $data['lines'], $data['scope'] === 'single_type',
        )));
    }

    private function isDeliveryPlan(Request $request, string $stockId): bool
    {
        $stock = Stock::query()->whereKey($stockId)->whereNotNull('net_type_id')->first();
        if ($stock === null) {
            return false;
        }
        app(SupervisorStaffAccess::class)->target($request, User::query()->findOrFail($stock->outside_worker_id));

        return true;
    }

    public function allocate(AllocateWeeklyStockRequest $request, string $stockId, GenerateStockItems $writer): JsonResponse
    {
        [$return] = $this->returnContext($request);
        $data = $request->validated();
        $supervisor = $this->supervisor($request);
        $itemsUrl = route('supervisor.weekly-stock.items', ['stockId' => $stockId, ...$return]);

        try {
            $writer->generate($supervisor, $stockId, $data['expected'], $data['lines'], $data['expected_rates'], $request);
        } catch (ValidationException $exception) {
            $errors = $exception->errors();
            if (isset($errors['already_allocated'])) {
                return response()->json(['status' => 'already_allocated', 'errors' => $errors, 'itemsUrl' => $itemsUrl], 409);
            }
            if (isset($errors['stale_stock'])) {
                return response()->json(['status' => 'stale_stock', 'errors' => $errors], 409);
            }
            if (isset($errors['stale_rates'])) {
                return response()->json(['status' => 'stale_rates', 'errors' => $errors], 409);
            }
            throw $exception;
        } catch (StockItemNumberUnavailable|QueryException $exception) {
            report($exception);

            return response()->json([
                'status' => 'generation_failed',
                'errors' => ['generation' => ['StockItems could not be generated. Try again or contact an administrator.']],
            ], 503);
        }

        return response()->json(['status' => 'allocated', 'itemsUrl' => $itemsUrl], 201);
    }

    /**
     * @param  Closure(): array<string, mixed>  $read
     * @return array<string, mixed>
     */
    private function readSnapshot(Closure $read): array
    {
        return DB::transaction(function (Connection $connection) use ($read): array {
            if ($connection->transactionLevel() === 1) {
                $connection->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            } elseif (! in_array($connection->scalar('SHOW transaction_isolation'), ['repeatable read', 'serializable'], true)) {
                throw new LogicException('Weekly Stock listing requires a consistent transaction snapshot.');
            }

            return $read();
        });
    }

    /** @return array<string, mixed> */
    private function itemDetails(Request $request, string $stockId): array
    {
        $supervisor = $this->supervisor($request);
        $today = CarbonImmutable::today(Stock::BUSINESS_TIMEZONE);
        $zoneId = $this->workforce->currentZone($supervisor->user_id, $today)['zoneId'];
        abort_if($zoneId === null, 404);

        $stock = $this->workforce->workersInZone($zoneId)
            ->join('iomdms.stocks as stock', 'stock.outside_worker_id', '=', 'worker.user_id')
            ->join('iomdms.zones as zone', 'zone.zone_id', '=', 'worker.zone_id')
            ->where('stock.stock_id', $stockId)
            ->first(['stock.stock_id', 'account.name as worker_name', 'zone.zone_name', 'stock.week_start_date', 'stock.planned_quantity', 'stock.status']);
        abort_if($stock === null, 404);

        [$return, $back] = $this->returnContext($request);

        $query = DB::table('iomdms.stock_items as item')->where('item.stock_id', $stockId)
            ->join('iomdms.net_types as type', 'type.net_type_id', '=', 'item.net_type_id');
        $breakdown = (clone $query)->select('type.net_type_id', 'type.type_name')
            ->selectRaw('COUNT(*) AS item_count')->groupBy('type.net_type_id', 'type.type_name')
            ->orderBy('type.type_name')->orderBy('type.net_type_id')->get();
        $items = $query->select('item.item_id', 'item.unique_net_no', 'type.type_name', 'item.status', 'item.progress_percent')
            ->selectRaw('item.applied_unit_price::text AS applied_unit_price')
            ->orderByRaw('length(item.unique_net_no)')->orderBy('item.unique_net_no')
            ->paginate(25)->appends($return)->toArray();

        return [
            'stock' => $stock,
            'breakdown' => $breakdown->all(),
            'items' => $items,
            'remainingQuantity' => max(0, $stock->planned_quantity - $items['total']),
            'backUrl' => route('supervisor.weekly-stock.index', $back),
            'allocationUrl' => EnableWeeklyStockAllocation::enabled()
                && $stock->status === StockStatus::Planned->value && $items['total'] === 0
                && $this->workforce->activeAllocationSupervisor($supervisor->user_id)
                ? route('supervisor.weekly-stock.allocation.show', ['stockId' => $stockId, ...$return])
                : null,
        ];
    }

    /** @return array{array<string, mixed>, array<string, mixed>} */
    private function returnContext(Request $request): array
    {
        $filters = Validator::make($request->query(), [
            'outside_worker_id' => ['nullable', 'uuid'],
            'week_start_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:0001-01-01'],
            'return_page' => ['nullable', 'integer', 'min:1', 'max:2147483647'],
        ]);
        abort_if($filters->fails(), 404);
        $return = array_filter($filters->validated());
        $back = $return;
        if (isset($back['return_page'])) {
            $back['page'] = $back['return_page'];
            unset($back['return_page']);
        }

        return [$return, $back];
    }

    /** @return array<string, mixed> */
    private function listing(Request $request): array
    {
        $supervisor = $this->supervisor($request);
        $today = CarbonImmutable::today(Stock::BUSINESS_TIMEZONE);
        $filters = Validator::make($request->query(), [
            'outside_worker_id' => ['nullable', 'uuid'],
            'week_start_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:0001-01-01'],
        ]);

        abort_if($filters->fails(), 404);
        $values = $filters->validated();
        $workerId = isset($values['outside_worker_id']) ? strtolower($values['outside_worker_id']) : null;
        $week = isset($values['week_start_date'])
            ? CarbonImmutable::parse($values['week_start_date'], Stock::BUSINESS_TIMEZONE)
                ->startOfWeek(CarbonInterface::MONDAY)->toDateString()
            : null;

        ['zoneId' => $zoneId, 'conflict' => $assignmentConflict] = $this->workforce->currentZone($supervisor->user_id, $today);
        $zone = $zoneId === null ? null : DB::table('iomdms.zones')->where('zone_id', $zoneId)->value('zone_name');

        $workers = $this->workforce->workersInZone($zoneId)
            ->select(['worker.user_id', 'account.name'])
            ->selectRaw(
                '(account.role = ? AND account.account_status = ? AND staff.onboarding_status = ? AND account.password_set_at IS NOT NULL AND account.email_verified_at IS NOT NULL) AS eligible',
                [UserRole::Worker->value, 'active', 'completed'],
            )
            ->orderBy('account.name')->orderBy('worker.user_id')->get();

        abort_if($workerId !== null && ! $workers->contains('user_id', $workerId), 404);

        $batches = $this->workforce->workersInZone($zoneId)
            ->join('iomdms.stocks as stock', 'stock.outside_worker_id', '=', 'worker.user_id')
            ->join('iomdms.zones as zone', 'zone.zone_id', '=', 'worker.zone_id')
            ->select('stock.stock_id', 'stock.outside_worker_id', 'account.name as worker_name', 'zone.zone_name', 'stock.week_start_date', 'stock.planned_quantity', 'stock.status')
            ->selectRaw(
                '(stock.status = ? AND NOT EXISTS (SELECT 1 FROM iomdms.stock_items WHERE stock_id = stock.stock_id)) AS manageable',
                [StockStatus::Planned->value],
            );

        if ($workerId !== null) {
            $batches->where('worker.user_id', $workerId);
        }
        if ($week !== null) {
            $batches->where('stock.week_start_date', $week);
        }

        $selectedFilters = ['outside_worker_id' => $workerId, 'week_start_date' => $week];
        $page = $batches->orderByDesc('stock.week_start_date')->orderByDesc('stock.stock_id')
            ->paginate(20)->appends(array_filter($selectedFilters));
        $allocationEnabled = EnableWeeklyStockAllocation::enabled() && $zoneId !== null
            && $this->workforce->activeAllocationSupervisor($supervisor->user_id);

        if ($allocationEnabled) {
            $eligibleWorkers = $workers->where('eligible', true)->keyBy('user_id');
            $coveredWeeks = [];
            foreach ($page->items() as $batch) {
                $batch->allocatable = false;
                if (! $batch->manageable || $batch->planned_quantity > Stock::MAX_PLANNED_QUANTITY || ! $eligibleWorkers->has($batch->outside_worker_id)) {
                    continue;
                }
                $coveredWeeks[$batch->week_start_date] ??= $this->workforce->canAllocateWeek(
                    $supervisor->user_id, $zoneId, $today, CarbonImmutable::parse($batch->week_start_date, Stock::BUSINESS_TIMEZONE),
                );
                $batch->allocatable = $coveredWeeks[$batch->week_start_date]
                    && $this->options->hasCapacity($batch->outside_worker_id, $batch->week_start_date, $batch->planned_quantity);
            }
        }

        // Count, fetch and serialize the paginated rows before the snapshot ends.
        return [
            'batches' => $page->toArray(),
            'filters' => $selectedFilters,
            'zone' => $zone,
            'assignmentConflict' => $assignmentConflict,
            'workers' => $workers->all(),
            'currentWeek' => $today->startOfWeek(CarbonInterface::MONDAY)->toDateString(),
            'maxPlannedQuantity' => Stock::MAX_PLANNED_QUANTITY,
        ];
    }

    public function store(StoreWeeklyStockRequest $request): RedirectResponse
    {
        $this->saveBatch($request);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Weekly batch created.']);

        return to_route('supervisor.weekly-stock.index');
    }

    public function update(StoreWeeklyStockRequest $request, string $stockId): RedirectResponse
    {
        $this->saveBatch($request, $stockId);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Weekly batch updated.']);

        return back(fallback: route('supervisor.weekly-stock.index'));
    }

    public function cancel(Request $request, string $stockId): RedirectResponse
    {
        $supervisor = $this->supervisor($request);
        $today = CarbonImmutable::today(Stock::BUSINESS_TIMEZONE);

        DB::transaction(function () use ($stockId, $supervisor, $today): void {
            $stock = $this->lockBatch($stockId);
            $zoneId = $this->workforce->lockCurrentZoneId($supervisor->user_id, $today);
            $this->ensureManageable($stock, $zoneId);
            $stock->status = StockStatus::Cancelled;
            $stock->save();
        }, 3);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Weekly batch cancelled.']);

        return back(fallback: route('supervisor.weekly-stock.index'));
    }

    private function saveBatch(StoreWeeklyStockRequest $request, ?string $stockId = null): void
    {
        $supervisor = $this->supervisor($request);
        $data = $request->validated();
        $today = $request->actionDate();
        $week = CarbonImmutable::parse($data['week_start_date'], Stock::BUSINESS_TIMEZONE);

        try {
            DB::transaction(function () use ($supervisor, $data, $today, $week, $stockId): void {
                $stock = $stockId === null ? new Stock : $this->lockBatch($stockId);
                $zoneId = $this->workforce->lockCurrentZoneId($supervisor->user_id, $today);

                if ($stockId !== null) {
                    $this->ensureManageable($stock, $zoneId);
                }

                if ($zoneId === null || $this->workforce->lockWorkerZone($data['outside_worker_id'], eligibleOnly: true) !== $zoneId) {
                    throw ValidationException::withMessages([
                        'outside_worker_id' => 'Select an eligible outside worker in your authorized zone.',
                    ]);
                }

                if (! $this->workforce->coversWeek($supervisor->user_id, $zoneId, $today, $week)) {
                    throw ValidationException::withMessages([
                        'week_start_date' => 'Your zone assignment must cover the entire production week.',
                    ]);
                }

                if ($this->workforce->hasWeekConflict($supervisor->user_id, $zoneId, $week)) {
                    throw ValidationException::withMessages([
                        'week_start_date' => 'Zone assignments overlap during this production week. Contact a Manager to resolve the conflict.',
                    ]);
                }

                $existing = Stock::query()->where('outside_worker_id', $data['outside_worker_id'])
                    ->where('week_start_date', $week->toDateString())
                    ->where('status', '<>', StockStatus::Cancelled->value);
                if ($stockId !== null) {
                    $existing->whereKeyNot($stockId);
                }
                if ($existing->exists()) {
                    $this->rejectDuplicateWeek();
                }

                $stock->fill($data);
                if ($stockId === null) {
                    $stock->status = StockStatus::Planned;
                }
                $stock->save();
            }, 3);
        } catch (UniqueConstraintViolationException $exception) {
            if ($exception->index !== 'uq_stocks_worker_week_active') {
                throw $exception;
            }

            $this->rejectDuplicateWeek();
        }
    }

    private function rejectDuplicateWeek(): never
    {
        throw ValidationException::withMessages([
            'week_start_date' => 'This worker already has a stock for the selected week.',
        ]);
    }

    private function lockBatch(string $stockId): Stock
    {
        // Lock the parent before checking its children or changing the batch.
        return Stock::query()->whereKey($stockId)->lockForUpdate()->firstOrFail();
    }

    private function ensureManageable(Stock $stock, ?string $zoneId): void
    {
        if ($stock->net_type_id !== null) {
            throw ValidationException::withMessages(['batch' => 'Manage this plan through Stock Assignment.']);
        }
        abort_unless($zoneId !== null && $this->workforce->lockWorkerZone($stock->outside_worker_id) === $zoneId, 404);

        if ($stock->status !== StockStatus::Planned ||
            DB::table('iomdms.stock_items')->where('stock_id', $stock->getKey())->exists()) {
            throw ValidationException::withMessages([
                'batch' => 'Only Planned batches without stock items can be edited or cancelled.',
            ]);
        }

    }

    private function supervisor(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && $this->workforce->hasSupervisorProfile($user->user_id), 403);

        return $user;
    }
}
