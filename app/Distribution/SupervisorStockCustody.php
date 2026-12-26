<?php

namespace App\Distribution;

use App\Accounts\SupervisorStaffAccess;
use App\BusinessClock;
use App\Manufacturing\ProductionMonitoring;
use App\Manufacturing\WeeklyStockWorkforce;
use App\Manufacturing\WorkerItemCustody;
use App\Models\User;
use App\UserRole;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use stdClass;

final class SupervisorStockCustody
{
    public function __construct(private readonly SupervisorStaffAccess $access, private readonly WeeklyStockWorkforce $workforce,
        private readonly WorkerItemCustody $custody, private readonly RouteExecution $execution) {}

    public function actor(Request $request, bool $lock = false): User
    {
        abort_unless($request->user() instanceof User && $request->user()->supportedRole() === UserRole::Supervisor, 403);

        return $this->access->actor($request, $lock);
    }

    private function zone(User $actor): ?stdClass
    {
        $zone = $this->workforce->currentZone($actor->getKey(), app(BusinessClock::class)->today())['zoneId'];

        return $zone !== null && $this->access->currentAssignments($actor)->where('zone_id', $zone)->exists()
            ? DB::table('iomdms.zones')->where('zone_id', $zone)->first(['zone_id', 'zone_name', 'delivery_day']) : null;
    }

    public function assignments(?string $zone): Builder
    {
        return DB::table('iomdms.route_assignments as a')->join('iomdms.routes as r', 'r.route_id', '=', 'a.route_id')
            ->join('iomdms.zones as zone', 'zone.zone_id', '=', 'r.zone_id')
            ->join('iomdms.delivery_staff as driver_profile', 'driver_profile.user_id', '=', 'a.delivery_staff_id')
            ->join('iomdms.system_users as driver', 'driver.user_id', '=', 'a.delivery_staff_id')
            ->join('iomdms.vehicles as vehicle', 'vehicle.vehicle_id', '=', 'a.vehicle_id')
            ->where('r.status', 'approved')->where('a.status', '<>', 'cancelled')
            ->when($zone === null, fn (Builder $query) => $query->whereRaw('false'), fn (Builder $query) => $query->where('r.zone_id', $zone))
            ->select('a.*', 'r.route_name', 'r.zone_id', 'zone.delivery_day', 'r.status as route_status', 'driver.name as driver_name',
                'vehicle.number as vehicle_number', 'vehicle.owner_delivery_staff_id', 'vehicle.status as vehicle_status', 'driver_profile.zone_id as driver_zone_id');
    }

    public function assignment(User $actor, string $id): stdClass
    {
        $zone = $this->zone($actor);
        abort_if($zone === null, 403);
        $assignment = $this->assignments($zone->zone_id)->where('a.assign_id', $id)->first();
        abort_if($assignment === null, 404);

        return $assignment;
    }

    public function ready(stdClass $assignment): bool
    {
        return PreJourneyDispatch::canIssue($assignment, app(BusinessClock::class)->today()->toDateString())
            && CarbonImmutable::parse($assignment->schedule_date)->isoWeekday() === (int) $assignment->delivery_day
            && $this->execution->activeStaff($assignment->delivery_staff_id, UserRole::Driver)
            && ! DB::table('iomdms.driver_leave_requests')->where('delivery_staff_id', $assignment->delivery_staff_id)->where('status', 'approved')
                ->whereDate('start_date', '<=', $assignment->schedule_date)->whereDate('end_date', '>=', $assignment->schedule_date)->exists();
    }

    public function stocks(stdClass $assignment): Builder
    {
        return DB::table('iomdms.route_stops as stop')->join('iomdms.stocks as stock', 'stock.outside_worker_id', '=', 'stop.outside_worker_id')
            ->join('iomdms.outside_workers as worker_profile', 'worker_profile.user_id', '=', 'stock.outside_worker_id')
            ->join('iomdms.system_users as worker', 'worker.user_id', '=', 'stock.outside_worker_id')
            ->join('iomdms.company_staff as staff', 'staff.user_id', '=', 'stock.outside_worker_id')
            ->join('iomdms.net_types as net', 'net.net_type_id', '=', 'stock.net_type_id')
            ->where('stop.route_id', $assignment->route_id)->where('worker_profile.zone_id', $assignment->zone_id)
            ->whereDate('stock.week_start_date', $assignment->schedule_date)->whereIn('stock.status', ['nets_assigned', 'in_progress', 'completed'])
            ->select('stock.*', 'worker.name as worker_name', 'staff.employee_code', 'net.type_name', 'stop.stop_sequence')
            ->orderBy('stop.stop_sequence')->orderBy('stock.stock_id');
    }

    /** @param list<string> $stocks
     * @return Collection<int, stdClass>
     */
    public function items(array $stocks): Collection
    {
        return DB::table('iomdms.stock_items as item')->join('iomdms.stocks as parent', 'parent.stock_id', '=', 'item.stock_id')
            ->whereIn('item.stock_id', $stocks)->orderBy('item.unique_net_no')->get(['item.*', 'parent.outside_worker_id']);
    }

    /** @param Collection<int, stdClass> $items
     * @param  array<string, array<string, mixed>>  $evidence
     * @param  array<string, bool>  $notReceived
     * @param  array<string, string>  $pendingItems
     * @return array<string, mixed>
     */
    private function card(stdClass $stock, stdClass $assignment, Collection $items, array $evidence, bool $ready, array $pendingItems, array $notReceived = []): array
    {
        $eligible = [];
        $issued = 0;
        $delivered = 0;
        $itemIds = array_values($items->map(static fn (stdClass $item): string => $item->item_id)->all());
        $pendingIds = array_values(array_intersect($itemIds, array_keys($pendingItems)));
        $summary = StockCustodySummary::summarize($itemIds, $evidence, $pendingItems, (int) $stock->planned_quantity);
        $consistent = $stock->status === 'nets_assigned' && $items->count() === (int) $stock->planned_quantity
            && ! $items->contains(fn (stdClass $item) => $item->net_type_id !== $stock->net_type_id || $item->status !== 'planned');
        $now = CarbonImmutable::now();
        foreach ($items as $item) {
            $state = $evidence[$item->item_id];
            if ($state['state'] !== 'needs_review' && $state['dispatchAssignment'] === $assignment->assign_id && $state['dispatchedAt'] !== null) {
                $issued++;
                if ($state['deliveredAt'] !== null) {
                    $delivered++;
                }
            }
            $snapshot = $consistent && $ready ? TransferEligibility::snapshot(TransferOperation::Dispatch, $item, $state, $assignment->assign_id, $assignment->delivery_staff_id, $now) : null;
            if ($snapshot !== null && $snapshot['classification'] === 'initial_dispatch' && ! in_array($item->item_id, $pendingIds, true) && ! isset($notReceived[$item->item_id])) {
                $eligible[] = $item->item_id;
            }
        }

        $notReceivedNumbers = $items->filter(fn (stdClass $item): bool => isset($notReceived[$item->item_id])
            && ! isset($pendingItems[$item->item_id]) && in_array($evidence[$item->item_id]['holderKind'], [null, 'company'], true)
            && $evidence[$item->item_id]['state'] !== 'needs_review')->pluck('unique_net_no')->values()->all();
        $custodyStatus = $notReceivedNumbers !== [] && $summary['status'] === 'Mixed Custody' ? 'Partial Receipt / Mixed Custody' : $summary['status'];

        return ['stock_id' => $stock->stock_id, 'worker_name' => $stock->worker_name, 'employee_code' => $stock->employee_code,
            'type_name' => $stock->type_name, 'quantity' => (int) $stock->planned_quantity, 'sequence' => (int) $stock->stop_sequence,
            'issued' => $issued, 'remaining' => max(0, (int) $stock->planned_quantity - $issued), 'eligible_ids' => $eligible,
            'awaiting_receiver' => count($pendingIds), 'worker_received' => $delivered,
            'delivery_status' => $delivered === (int) $stock->planned_quantity ? 'Delivered' : ($delivered > 0 ? 'Partially Delivered' : 'Not Delivered'),
            'custody_status' => $custodyStatus, 'custody_counts' => $summary['counts'], 'not_received_numbers' => $notReceivedNumbers];
    }

    /** @return array<string, mixed> */
    public function index(Request $request): array
    {
        return app(ProductionMonitoring::class)->snapshot(fn (): array => $this->readIndex($request));
    }

    /** @return array<string, mixed> */
    private function readIndex(Request $request): array
    {
        $actor = $this->actor($request);
        $data = $request->validate(['assignment' => ['nullable', 'uuid'], 'mode' => ['nullable', Rule::in(['issue', 'receive'])]]);
        $zone = $this->zone($actor);
        $base = $this->assignments($zone?->zone_id);
        $dates = (clone $base)->reorder()->distinct()->pluck('a.schedule_date')->all();
        $selection = app(RouteAssignmentFilters::class)->resolve($request, $zone === null ? null : (int) $zone->delivery_day, array_values($dates));
        $filters = $selection['filters'];
        $mode = $data['mode'] ?? 'issue';
        $routeId = $data['assignment'] ?? '';
        if ($filters['week'] !== 'all') {
            $view = $selection['viewingPeriod'];
            $view === null ? $base->whereRaw('false') : $base->whereDate('a.schedule_date', '>=', $view['start'])->whereDate('a.schedule_date', '<', $view['end']);
        }
        $routes = $base->orderByDesc('a.schedule_date')->orderBy('r.route_name')->get();
        $selected = $routeId === '' ? null : $routes->firstWhere('assign_id', $routeId);
        abort_if($routeId !== '' && $selected === null, 404);
        $stocks = null;
        $ready = $selected !== null && $this->ready($selected);
        if ($selected !== null && $mode === 'issue') {
            $query = $this->stocks($selected);
            if ($filters['search'] !== '') {
                $needle = '%'.addcslashes($filters['search'], '\\%_').'%';
                $query->where(fn (Builder $q) => $q->where('worker.name', 'ilike', $needle)->orWhere('staff.employee_code', 'ilike', $needle)
                    ->orWhereRaw('stock.stock_id::text ILIKE ?', [$needle])->orWhereExists(fn (Builder $net) => $net->from('iomdms.stock_items as searched')->whereColumn('searched.stock_id', 'stock.stock_id')->where('searched.unique_net_no', 'ilike', $needle)));
            }
            $stocks = $query->paginate(12)->withQueryString();
            $items = $this->items(array_values(collect($stocks->items())->pluck('stock_id')->all()));
            $evidence = $this->custody->evidence($items);
            $groups = $items->groupBy('stock_id');
            $pendingItems = $this->pendingItems($items);
            $notReceived = $this->notReceivedItems($items);
            $stocks->through(fn (stdClass $stock): array => $this->card($stock, $selected, $groups->get($stock->stock_id, collect()), $evidence, $ready, $pendingItems, $notReceived));
        }

        return ['zone' => $zone, 'weeks' => $selection['weeks'], 'viewingPeriod' => $selection['viewingPeriod'],
            'pendingCompanyReturns' => array_values(array_filter(app(ReceiverVerification::class)->pending($request), fn ($offer): bool => $selected !== null
                ? $offer['route_assignment_id'] === $selected->assign_id
                : ($filters['week'] === 'all' || ($selection['viewingPeriod'] !== null && $offer['schedule_date'] >= $selection['viewingPeriod']['start'] && $offer['schedule_date'] < $selection['viewingPeriod']['end'])))),
            'companyReturn' => $selected === null ? null : app(CompanyStockReturn::class)->read($selected),
            'collectionStocks' => $selected === null ? [] : app(PreviousStockCollection::class)->routeCards($selected, $filters['search']),
            'filters' => ['search' => $filters['search'], 'week' => $filters['week'], 'week_start' => $filters['week_start'], 'assignment' => $routeId, 'mode' => $mode],
            'routes' => $routes->map(fn (stdClass $row): array => ['assign_id' => $row->assign_id, 'route_name' => $row->route_name, 'driver_name' => $row->driver_name, 'vehicle_number' => $row->vehicle_number, 'schedule_date' => $row->schedule_date])->all(),
            'selectedRoute' => $selected === null ? null : ['assign_id' => $selected->assign_id, 'route_name' => $selected->route_name, 'driver_name' => $selected->driver_name, 'vehicle_number' => $selected->vehicle_number, 'schedule_date' => $selected->schedule_date, 'can_issue' => $ready], 'stocks' => $stocks];
    }

    /** @return array<string, mixed> */
    public function details(Request $request, string $assignmentId, string $stockId): array
    {
        return app(ProductionMonitoring::class)->snapshot(fn (): array => $this->readDetails($request, $assignmentId, $stockId));
    }

    /** @return array<string, mixed> */
    private function readDetails(Request $request, string $assignmentId, string $stockId): array
    {
        $assignment = $this->assignment($this->actor($request), $assignmentId);
        $stock = $this->stocks($assignment)->where('stock.stock_id', $stockId)->first();
        abort_if($stock === null, 404);
        $items = $this->items([$stockId]);
        $card = $this->card($stock, $assignment, $items, $this->custody->evidence($items), $this->ready($assignment), $this->pendingItems($items), $this->notReceivedItems($items));

        return ['history' => app(StockReceiptHistory::class)->forStocks([$stockId])[$stockId] ?? [], 'stock' => $card, 'route' => ['route_name' => $assignment->route_name, 'driver_name' => $assignment->driver_name, 'vehicle_number' => $assignment->vehicle_number],
            'items' => $items->map(fn (stdClass $item): array => ['item_id' => $item->item_id, 'net_number' => $item->unique_net_no, 'eligible' => in_array($item->item_id, $card['eligible_ids'], true)])->all()];
    }

    /** @param Collection<int, stdClass> $items
     * @return array<string, bool>
     */
    private function notReceivedItems(Collection $items): array
    {
        if ($items->isEmpty()) {
            return [];
        }

        return array_fill_keys(CompanyReceiptFinalization::shortages(array_values($items->map(static fn (stdClass $item): string => $item->item_id)->all())), true);
    }

    /**
     * @param  Collection<int, stdClass>  $items
     * @return array<string, string>
     */
    private function pendingItems(Collection $items): array
    {
        return $items->isEmpty() ? [] : DB::table('iomdms.stock_handover_items as line')
            ->join('iomdms.stock_handovers as handover', 'handover.handover_id', '=', 'line.handover_id')
            ->whereIn('line.stock_item_id', $items->pluck('item_id'))->where('line.verification_required', true)
            ->where('line.outcome', 'pending')->where('handover.status', 'pending')->where('handover.protocol_version', 1)
            ->whereIn('handover.type', ['company_to_driver', 'driver_to_worker'])
            ->get(['line.stock_item_id', 'handover.type'])
            ->mapWithKeys(static fn (stdClass $row): array => [(string) $row->stock_item_id => (string) $row->type])->all();
    }
}
