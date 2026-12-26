<?php

namespace App\Http\Controllers\Supervisor;

use App\Accounts\SupervisorStaffAccess;
use App\BusinessClock;
use App\Http\Controllers\Controller;
use App\Manufacturing\DeliveryStockPlanning;
use App\Manufacturing\StockItemNumberUnavailable;
use App\Manufacturing\WeeklyStockWorkforce;
use App\Models\Stock;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class StockAssignmentController extends Controller
{
    public function __construct(private readonly SupervisorStaffAccess $access, private readonly DeliveryStockPlanning $planning, private readonly WeeklyStockWorkforce $workforce) {}

    public function index(Request $request): Response
    {
        $actor = $this->access->actor($request);
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:160'], 'state' => ['nullable', Rule::in(['planned', 'assigned', 'in_progress', 'cancelled'])],
            'week' => ['nullable', Rule::in(['current', 'upcoming', 'previous', 'all'])], 'week_start' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $zone = $this->access->currentAssignments($actor)->join('iomdms.zones as zone', 'zone.zone_id', '=', 'supervisor_zone_assignments.zone_id')->first(['zone.zone_id', 'zone.zone_name', 'zone.delivery_day']);
        $upcoming = $zone === null ? null : $this->planning->upcoming((int) $zone->delivery_day);
        $workers = $this->access->verifiedAccounts($this->access->query($actor)->where('system_users.role', 'outside_worker')->orderBy('system_users.name'));
        $current = $upcoming === null ? null : ['start' => CarbonImmutable::parse($upcoming['start'])->subWeek()->toDateString(), 'end' => $upcoming['start']];
        $period = ($filters['week'] ?? 'all') === 'current' ? $current : $upcoming;
        $history = $current === null ? [] : Stock::query()->whereIn('outside_worker_id', $workers->modelKeys())
            ->whereDate('week_start_date', '<', $current['start'])->select('week_start_date')->distinct()->orderByDesc('week_start_date')->get()
            ->map(fn (Stock $stock): array => ['start' => $stock->week_start_date->toDateString(), 'end' => $stock->week_start_date->addWeek()->toDateString()])->all();
        $week = $filters['week'] ?? 'all';
        $historicalStart = $week === 'previous' ? ($filters['week_start'] ?? ($history[0]['start'] ?? '')) : '';
        if ($week === 'previous' && filled($historicalStart) && ! in_array($historicalStart, array_column($history, 'start'), true)) {
            throw ValidationException::withMessages(['week_start' => 'Select an available previous delivery week.']);
        }
        $viewingPeriod = match ($week) {
            'current' => $current,
            'upcoming' => $upcoming,
            'previous' => filled($historicalStart) ? ['start' => $historicalStart, 'end' => CarbonImmutable::parse($historicalStart)->addWeek()->toDateString()] : null,
            default => null,
        };
        $skills = DB::table('iomdms.worker_qualifications as skill')->join('iomdms.net_types as net', 'net.net_type_id', '=', 'skill.net_type_id')
            ->whereIn('skill.outside_worker_id', $workers->modelKeys())->where('skill.status', 'qualified')->where('net.status', 'active')->orderBy('net.type_name')
            ->get(['skill.outside_worker_id', 'skill.net_type_id', 'skill.weekly_capacity', 'net.type_name'])->groupBy('outside_worker_id');
        $occupied = $period === null ? collect() : Stock::query()->whereIn('outside_worker_id', $workers->modelKeys())
            ->whereDate('week_start_date', $period['start'])->where('status', '<>', 'cancelled')->pluck('stock_id', 'outside_worker_id');
        $usages = $period === null ? [] : $this->planning->usageForWorkers(array_values($workers->map(fn (User $worker): string => $worker->user_id)->all()), $period['start']);
        $choices = $workers->map(function (User $worker) use ($skills, $usages, $occupied): array {
            $usage = $usages[$worker->getKey()] ?? null;

            return ['user_id' => $worker->getKey(), 'name' => $worker->name, 'employee_code' => $worker->getAttribute('employee_code'), 'stock_id' => $occupied->get($worker->getKey()),
                'nets' => ($skills->get($worker->getKey()) ?? collect())->map(function ($skill) use ($usage): array {
                    $remaining = $usage === null || $usage['blocked'] !== null ? 0 : max(0, (int) $skill->weekly_capacity - ($usage['usage'][$skill->net_type_id] ?? 0));
                    if ($usage !== null && $usage['maximum'] !== null) {
                        $remaining = min($remaining, max(0, $usage['maximum'] - $usage['used']));
                    }

                    return ['net_type_id' => $skill->net_type_id, 'type_name' => $skill->type_name, 'weekly_capacity' => (int) $skill->weekly_capacity, 'remaining' => $remaining];
                })->values()->all()];
        })->values()->all();
        $query = Stock::query()->whereIn('stocks.outside_worker_id', $workers->modelKeys())->join('iomdms.system_users as worker', 'worker.user_id', '=', 'stocks.outside_worker_id')
            ->leftJoin('iomdms.net_types as net', 'net.net_type_id', '=', 'stocks.net_type_id')->select('stocks.*', 'worker.name as worker_name', 'net.type_name')
            ->withCount('items');
        if ($week !== 'all') {
            $viewingPeriod === null ? $query->whereRaw('false') : $query->whereDate('stocks.week_start_date', $viewingPeriod['start']);
        }
        if (filled($filters['search'] ?? null)) {
            $search = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim($filters['search'])).'%';
            $query->where(fn ($q) => $q->where('worker.name', 'ilike', $search)->orWhere('net.type_name', 'ilike', $search));
        }
        if (($filters['state'] ?? '') === 'assigned') {
            $query->whereHas('items');
        }
        if (($filters['state'] ?? '') === 'planned') {
            $query->where('stocks.status', 'planned')->whereDoesntHave('items');
        }
        if (($filters['state'] ?? '') === 'cancelled') {
            $query->where('stocks.status', 'cancelled');
        }
        if (($filters['state'] ?? '') === 'in_progress') {
            $query->where('stocks.status', 'in_progress');
        }
        $stocks = $query->orderByDesc('stocks.week_start_date')->orderBy('worker.name')->orderBy('stocks.stock_id')->paginate(12)->withQueryString();
        $stocks->through(fn (Stock $stock): array => [
            'stock_id' => $stock->getKey(), 'outside_worker_id' => $stock->outside_worker_id, 'worker_name' => $stock->getAttribute('worker_name'), 'net_type_id' => $stock->net_type_id, 'type_name' => $stock->getAttribute('type_name'),
            'planned_quantity' => (int) $stock->getRawOriginal('planned_quantity'), 'week_start_date' => $stock->week_start_date->toDateString(), 'week_end' => $stock->week_start_date->addDays(6)->toDateString(),
            'status' => $stock->status->value, 'item_count' => (int) $stock->getAttribute('items_count'),
        ]);
        $canPlan = $zone !== null && $week !== 'previous' && $this->workforce->coversWeek($actor->getKey(), $zone->zone_id, app(BusinessClock::class)->today(), CarbonImmutable::parse($period['start']))
            && ! $this->workforce->hasWeekConflict($actor->getKey(), $zone->zone_id, CarbonImmutable::parse($period['start']));

        return Inertia::render('supervisor/stock-assignment', ['stocks' => $stocks, 'workers' => $choices, 'period' => $period,
            'weeks' => ['current' => $current, 'upcoming' => $upcoming, 'previous' => $history], 'viewingPeriod' => $viewingPeriod,
            'hasZone' => $zone !== null, 'canPlan' => $canPlan,
            'filters' => ['search' => $filters['search'] ?? '', 'state' => $filters['state'] ?? '', 'week' => $week, 'week_start' => $historicalStart], 'maxQuantity' => Stock::MAX_PLANNED_QUANTITY]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->savedPlan($this->planning->save($request));

        return $this->success('Stock planned.');
    }

    public function update(Request $request, string $stockId): RedirectResponse
    {
        $this->savedPlan($this->planning->save($request, $stockId));

        return $this->success('Stock plan updated.');
    }

    public function cancel(Request $request, string $stockId): RedirectResponse
    {
        $this->planning->cancel($request, $stockId);

        return $this->success('Stock cancelled.');
    }

    public function assign(Request $request, string $stockId): RedirectResponse
    {
        try {
            $this->planning->assign($request, $stockId);
        } catch (QueryException|StockItemNumberUnavailable $exception) {
            report($exception);
            throw ValidationException::withMessages(['stock' => 'Nets could not be assigned. No partial assignment was saved. Please try again.']);
        }

        return $this->success('Nets assigned.');
    }

    public function nets(Request $request, string $stockId): JsonResponse
    {
        $actor = $this->access->actor($request);
        $stock = Stock::query()->whereKey($stockId)->whereIn('outside_worker_id', $this->access->query($actor)
            ->where('system_users.role', 'outside_worker')->select('system_users.user_id'))->firstOrFail();
        $this->access->target($request, User::query()->findOrFail($stock->outside_worker_id));

        return response()->json(['nets' => $stock->items()->join('iomdms.net_types as net', 'net.net_type_id', '=', 'stock_items.net_type_id')
            ->orderBy('stock_items.unique_net_no')->get(['stock_items.item_id', 'stock_items.unique_net_no', 'stock_items.status', 'net.type_name'])]);
    }

    private function savedPlan(Stock $stock): void
    {
        Inertia::flash('stockPlan', [
            'stock_id' => $stock->getKey(), 'outside_worker_id' => $stock->outside_worker_id,
            'worker_name' => User::query()->findOrFail($stock->outside_worker_id)->name,
            'net_type_id' => $stock->net_type_id, 'type_name' => DB::table('iomdms.net_types')->where('net_type_id', $stock->net_type_id)->value('type_name'),
            'planned_quantity' => (int) $stock->getRawOriginal('planned_quantity'),
            'week_start_date' => $stock->week_start_date->toDateString(), 'week_end' => $stock->week_start_date->addDays(6)->toDateString(),
            'status' => $stock->status->value, 'item_count' => 0,
        ]);
    }

    private function success(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return to_route('supervisor.stock-assignment.index');
    }
}
