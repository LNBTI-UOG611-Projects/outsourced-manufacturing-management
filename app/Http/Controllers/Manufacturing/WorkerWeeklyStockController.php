<?php

namespace App\Http\Controllers\Manufacturing;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnableWorkerManufacturingProgress;
use App\Manufacturing\RecordWorkerProgress;
use App\Manufacturing\WeeklyStockWorkforce;
use App\Manufacturing\WorkerItemCustody;
use App\Models\Stock;
use App\Models\User;
use App\StockItemStatus;
use App\StockStatus;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Connection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use LogicException;

final class WorkerWeeklyStockController extends Controller
{
    public function __construct(
        private readonly WeeklyStockWorkforce $workforce,
        private readonly WorkerItemCustody $custody,
    ) {}

    public function index(Request $request): Response
    {
        $worker = $request->user();
        abort_unless($worker instanceof User, 403);
        $filters = $this->filters($request);
        $current = CarbonImmutable::today(Stock::BUSINESS_TIMEZONE)->startOfWeek(CarbonInterface::MONDAY);
        $deliveryDay = (int) (DB::table('iomdms.outside_workers as worker')->join('iomdms.zones as zone', 'zone.zone_id', '=', 'worker.zone_id')->where('worker.user_id', $worker->getKey())->value('zone.delivery_day') ?? 1);
        $deliveryMode = Stock::query()->where('outside_worker_id', $worker->getKey())->whereNotNull('net_type_id')->exists();
        if ($deliveryMode) {
            $today = CarbonImmutable::today(Stock::BUSINESS_TIMEZONE);
            $current = $today->subDays(($today->isoWeekday() - $deliveryDay + 7) % 7);
        }
        $week = isset($filters['week']) ? CarbonImmutable::parse($filters['week'], Stock::BUSINESS_TIMEZONE) : $current;
        abort_unless($week->isMonday() || ($deliveryMode && $week->isoWeekday() === $deliveryDay) || Stock::query()->where('outside_worker_id', $worker->getKey())->where('week_start_date', $week->toDateString())->exists(), 404);

        $props = DB::transaction(function (Connection $db) use ($worker, $filters, $week, $current): array {
            if ($db->transactionLevel() === 1) {
                $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            } elseif (! in_array($db->scalar('SHOW transaction_isolation'), ['repeatable read', 'serializable'], true)) {
                throw new LogicException('Worker assignments require a consistent snapshot.');
            }
            abort_unless($this->workforce->activeVerifiedWorker($worker->user_id), 403);
            $headers = Stock::query()->where('outside_worker_id', $worker->user_id)
                ->where('week_start_date', $week->toDateString())->whereNot('status', StockStatus::Cancelled)
                ->whereHas('items')->get()->keyBy('stock_id');
            $assigned = 0;
            $completed = 0;
            $items = null;
            if ($headers->isNotEmpty()) {
                $base = DB::table('iomdms.stock_items as item')->whereIn('item.stock_id', $headers->keys());
                $totals = (clone $base)->select('item.stock_id')
                    ->selectRaw("count(*) AS quantity, count(*) FILTER (WHERE item.status IN ('completed', 'verified')) AS completed")
                    ->groupBy('item.stock_id')->get();
                $counts = $totals->pluck('quantity', 'stock_id');
                $assigned = (int) $totals->sum('quantity');
                $completed = (int) $totals->sum('completed');
                if (isset($filters['search'])) {
                    $base->whereRaw('strpos(lower(item.unique_net_no), lower(?)) > 0', [$filters['search']]);
                }
                if (isset($filters['status'])) {
                    $base->where('item.status', $filters['status']);
                }
                $items = $base->join('iomdms.net_types as type', 'type.net_type_id', '=', 'item.net_type_id')
                    ->select('item.item_id', 'item.stock_id', 'item.unique_net_no', 'type.type_name', 'item.status', 'item.progress_percent')
                    ->orderByRaw('length(item.unique_net_no)')->orderBy('item.unique_net_no')->paginate(20);
                $states = [];
                $defects = DB::table('iomdms.stock_item_discrepancies')->whereIn('stock_item_id', $items->getCollection()->pluck('item_id'))
                    ->where('category', 'manufacturing_defect')->where('status', 'open')->pluck('stock_item_id')->all();
                foreach ($items->getCollection()->groupBy('stock_id') as $stockId => $rows) {
                    $states += $this->custody->states($worker->user_id, $stockId, array_values($rows->map(fn ($item): string => $item->item_id)->all()));
                }
                $items->through(function ($item) use ($states, $headers, $counts, $defects): array {
                    $header = $headers->get($item->stock_id);
                    $count = (int) $counts->get($item->stock_id);
                    $custody = $states[$item->item_id];
                    unset($item->stock_id);

                    return [
                        ...(array) $item, 'custody' => $custody,
                        'can_update' => EnableWorkerManufacturingProgress::enabled() && $custody === 'with_worker'
                            && ! in_array($item->item_id, $defects, true)
                            && $header->status !== StockStatus::Completed && $count === (int) $header->getRawOriginal('planned_quantity')
                            && in_array($item->status, ['planned', 'in_progress'], true),
                    ];
                })->appends(array_diff_key($filters, ['page' => true]));
            }

            $previous = $week->subWeek()->toDateString();
            $next = $week->addWeek()->toDateString();

            return [
                'week' => $week->toDateString(),
                'weekEnd' => $week->addDays(6)->toDateString(),
                'currentWeek' => $current->toDateString(),
                'previousWeek' => strlen($previous) === 10 && $previous >= '0001-01-01' ? $previous : null,
                'nextWeek' => strlen($next) === 10 && $next <= '9999-12-24' ? $next : null,
                'filters' => $filters, 'assigned' => $assigned, 'completed' => $completed,
                'items' => $items?->toArray(),
                'progressEnabled' => EnableWorkerManufacturingProgress::enabled(),
            ];
        });

        return Inertia::render('worker/weekly-stock', $props);
    }

    public function update(Request $request, string $itemId, RecordWorkerProgress $progress): JsonResponse|RedirectResponse
    {
        $worker = $request->user();
        abort_unless($worker instanceof User && $this->workforce->activeVerifiedWorker($worker->user_id), 403);
        $filters = $this->filters($request);
        $body = $request->isJson() ? $request->json()->all() : $request->request->all();
        if (array_diff(array_keys($body), ['sections', 'expected_progress_percent']) !== []) {
            throw ValidationException::withMessages(['progress' => 'Submit only the completed sections and the saved progress.']);
        }
        $data = Validator::make($body, [
            'sections' => ['required', 'integer:strict', 'between:0,5'],
            'expected_progress_percent' => ['required', 'integer:strict', 'between:0,100'],
        ])->validate();
        $changed = $progress->record($worker->user_id, $itemId, $data['sections'], $data['expected_progress_percent']);

        if ($request->expectsJson()) {
            return response()->json(['saved' => $changed]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => $changed ? 'Manufacturing progress saved.' : 'This progress is already saved.']);

        return to_route('worker.weekly-stock.index', $filters);
    }

    /** @return array<string, mixed> */
    private function filters(Request $request): array
    {
        $validator = Validator::make($request->query(), [
            'week' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:0001-01-01', 'before_or_equal:9999-12-24'],
            'search' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', Rule::enum(StockItemStatus::class)],
            'page' => ['nullable', 'integer', 'min:1', 'max:2147483647'],
        ]);
        abort_if($validator->fails(), 404);
        $filters = $validator->validated();

        return array_filter($filters, fn ($value): bool => $value !== null && $value !== '');
    }
}
