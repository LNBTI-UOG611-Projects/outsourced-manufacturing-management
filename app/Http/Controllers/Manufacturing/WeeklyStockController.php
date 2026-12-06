<?php

namespace App\Http\Controllers\Manufacturing;

use App\Http\Controllers\Controller;
use App\Http\Requests\Manufacturing\StoreWeeklyStockRequest;
use App\Manufacturing\WeeklyStockWorkforce;
use App\Models\Stock;
use App\Models\User;
use App\StockStatus;
use App\UserRole;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Connection;
use Illuminate\Database\UniqueConstraintViolationException;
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
    public function __construct(private readonly WeeklyStockWorkforce $workforce) {}

    public function index(Request $request): Response
    {
        $listing = DB::transaction(function (Connection $connection) use ($request): array {
            if ($connection->transactionLevel() === 1) {
                $connection->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            } elseif (! in_array($connection->scalar('SHOW transaction_isolation'), ['repeatable read', 'serializable'], true)) {
                throw new LogicException('Weekly Stock listing requires a consistent transaction snapshot.');
            }

            return $this->listing($request);
        });

        return Inertia::render('supervisor/weekly-stock/index', $listing);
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
                '(account.role = ? AND account.account_status = ? AND staff.status = ?) AS eligible',
                [UserRole::Worker->value, 'active', 'active'],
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

        // Count, fetch and serialize the paginated rows before the snapshot ends.
        return [
            'batches' => $batches->orderByDesc('stock.week_start_date')->orderByDesc('stock.stock_id')
                ->paginate(20)->appends(array_filter($selectedFilters))->toArray(),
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
