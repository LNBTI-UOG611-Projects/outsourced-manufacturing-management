<?php

namespace App\Distribution;

use App\BusinessClock;
use App\Manufacturing\ProductionMonitoring;
use App\Manufacturing\WorkerItemCustody;
use App\Models\Stock;
use App\Models\User;
use App\UserRole;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

final class DriverHandovers
{
    public function __construct(private readonly ReceiverVerification $receipts, private readonly WorkerItemCustody $custody,
        private readonly RouteExecution $journeys, private readonly ProductionMonitoring $monitoring, private readonly DriverHandoverWeeks $weeks) {}

    /** @return array<string, mixed> */
    public function index(Request $request): array
    {
        abort_unless($request->user() instanceof User && $request->user()->supportedRole() === UserRole::Driver, 403);

        return $this->monitoring->snapshot(fn (): array => $this->readIndex($request));
    }

    /** @return array<string, mixed> */
    private function readIndex(Request $request): array
    {
        $driver = $this->receipts->actor($request);
        abort_unless($driver->supportedRole() === UserRole::Driver, 403);
        $id = $driver->getKey();
        $base = DB::table('iomdms.route_assignments as a')->join('iomdms.routes as r', 'r.route_id', '=', 'a.route_id')
            ->join('iomdms.zones as z', 'z.zone_id', '=', 'r.zone_id')
            ->join('iomdms.vehicles as v', 'v.vehicle_id', '=', 'a.vehicle_id')
            ->join('iomdms.route_stops as stop', 'stop.route_id', '=', 'r.route_id')
            ->join('iomdms.outside_workers as worker', 'worker.user_id', '=', 'stop.outside_worker_id')
            ->join('iomdms.system_users as account', 'account.user_id', '=', 'worker.user_id')
            ->join('iomdms.company_staff as staff', 'staff.user_id', '=', 'worker.user_id')
            ->join('iomdms.stocks as s', 's.outside_worker_id', '=', 'worker.user_id')
            ->leftJoin('iomdms.route_stop_visits as visit', fn ($join) => $join->on('visit.route_stop_id', '=', 'stop.stop_id')
                ->on('visit.route_assignment_id', '=', 'a.assign_id')->on('visit.route_id', '=', 'r.route_id'))
            ->whereColumn('worker.zone_id', 'r.zone_id')->where('s.status', '<>', 'cancelled')
            ->whereExists(fn (Builder $offer) => $offer->selectRaw('1')->from('iomdms.stock_handovers as offer')
                ->whereColumn('offer.route_assignment_id', 'a.assign_id')->whereColumn('offer.stock_id', 's.stock_id')
                ->where('offer.type', 'company_to_driver')->where('offer.to_user_id', $id)->where('offer.protocol_version', 1));
        self::scopeToDriver($base, $id);
        // Route choices are independent of stocks/offers and search, but always Driver-scoped.
        $assigned = DB::table('iomdms.route_assignments as a')->join('iomdms.routes as r', 'r.route_id', '=', 'a.route_id')
            ->join('iomdms.zones as z', 'z.zone_id', '=', 'r.zone_id')
            ->join('iomdms.vehicles as v', 'v.vehicle_id', '=', 'a.vehicle_id');
        self::scopeToDriver($assigned, $id);
        $routes = $assigned->orderBy('a.schedule_date')->orderBy('r.route_name')->orderBy('a.assign_id')
            ->get(['a.assign_id', 'a.route_id', 'a.delivery_staff_id', 'a.schedule_date', 'r.route_name', 'z.delivery_day', 'v.number as vehicle_number', 'a.status as assignment_status', 'a.started_at', 'a.finished_at']);
        $selection = $this->weeks->withRoutes($this->weeks->resolve($request, $routes), $routes);
        $filters = $selection['filters'];
        $base->whereIn('a.assign_id', array_column($selection['routes'], 'assign_id'));
        foreach (['assignment' => 'a.assign_id'] as $filter => $column) {
            if ($filters[$filter] !== '') {
                $base->where($column, $filters[$filter]);
            }
        }
        $selection['workerOptions'] = [];
        $selection['routeReady'] = false;
        $selectedCollectionRoute = $routes->firstWhere('assign_id', $filters['assignment']);
        $collectionWorker = $filters['stock'] === '' ? null : (DB::table('iomdms.stocks')->where('stock_id', $filters['stock'])->value('outside_worker_id') ?? '');
        $selection['collectionStocks'] = $selectedCollectionRoute === null ? [] : app(PreviousStockCollection::class)->routeCards($selectedCollectionRoute, $filters['search'], $collectionWorker);
        $selection['companyReturn'] = $selectedCollectionRoute === null ? null : app(CompanyStockReturn::class)->read($selectedCollectionRoute);
        $selection['returnArrivalAllowed'] = $selectedCollectionRoute !== null && $selectedCollectionRoute->assignment_status === 'in_progress'
            && app(CompanyStockReturn::class)->allStopsComplete($selectedCollectionRoute->assign_id, $selectedCollectionRoute->route_id);
        $selection['simulationAllowed'] = app(DriverStopArrival::class)->simulationAllowed();
        if ($filters['assignment'] === '') {
            $base->whereRaw('false');
        } else {
            // Build dropdown options before stock/search narrowing, in two batched reads.
            $workers = (clone $base)->reorder()->distinct()->get(['s.stock_id', 'account.name', 'staff.employee_code']);
            $nets = DB::table('iomdms.stock_items')->whereIn('stock_id', $workers->pluck('stock_id'))->orderBy('unique_net_no')->get(['stock_id', 'unique_net_no']);
            foreach ($workers as $worker) {
                $selection['workerOptions'][] = ['value' => 'stock:'.$worker->stock_id, 'stock' => $worker->stock_id, 'search' => '', 'label' => $worker->name.' / '.$worker->employee_code];
            }
            $byStock = $workers->keyBy('stock_id');
            foreach ($nets as $net) {
                $worker = $byStock[$net->stock_id];
                $selection['workerOptions'][] = ['value' => 'net:'.$net->unique_net_no, 'stock' => $net->stock_id, 'search' => $net->unique_net_no,
                    'label' => $net->unique_net_no.' / '.$worker->name.' / '.$worker->employee_code];
            }
            $routeOffers = DB::table('iomdms.stock_handovers')->where('route_assignment_id', $filters['assignment'])
                ->where('type', 'company_to_driver')->where('protocol_version', 1)->where('to_user_id', $id)->get();
            $routeLines = DB::table('iomdms.stock_handover_items')->whereIn('handover_id', $routeOffers->pluck('handover_id'))->get();
            $selected = $routes->firstWhere('assign_id', $filters['assignment']);
            $selection['routeReady'] = $selected !== null && $selected->assignment_status === 'scheduled'
                && $selected->started_at === null && $selected->finished_at === null
                && DriverReceiptReadiness::ready($routeOffers, $routeLines, $id);
        }
        if ($filters['stock'] !== '') {
            $base->where('s.stock_id', $filters['stock']);
        }
        if ($filters['search'] !== '') {
            $pattern = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $filters['search']).'%';
            $base->where(fn (Builder $search) => $search->where('account.name', 'ilike', $pattern)->orWhere('staff.employee_code', 'ilike', $pattern)
                ->orWhereExists(fn (Builder $net) => $net->selectRaw('1')->from('iomdms.stock_items as searched')
                    ->whereColumn('searched.stock_id', 's.stock_id')->where('searched.unique_net_no', 'ilike', $pattern)));
        }
        if ($filters['direction'] === 'deliver') {
            $this->currentlyHeld($base, $id);
        }
        $page = $base->orderBy('a.schedule_date')->orderBy('a.assign_id')->orderBy('stop.stop_sequence')->orderBy('s.stock_id')
            ->paginate(12, ['s.stock_id', 's.outside_worker_id', 'account.name as worker_name', 'staff.employee_code',
                'a.assign_id', 'a.route_id', 'a.schedule_date', 'a.status as journey_status', 'a.started_at', 'a.finished_at',
                'r.route_name', 'r.zone_id', 'v.owner_delivery_staff_id', 'stop.stop_id', 'stop.stop_sequence', 'visit.visit_id', 'visit.status as visit_status'])
            ->appends(array_filter($filters));
        $rows = collect($page->items());
        if ($rows->isEmpty()) {
            return $selection + ['stocks' => $page, 'today' => app(BusinessClock::class)->today()->toDateString()];
        }
        $stockIds = $rows->pluck('stock_id')->unique()->values()->all();
        $assignmentIds = $rows->pluck('assign_id')->unique()->values()->all();
        // Include every relevant stock at these stops, even outside the current page/search.
        $stopStocks = DB::table('iomdms.stocks as s')->join('iomdms.route_stops as stop', 'stop.outside_worker_id', '=', 's.outside_worker_id')
            ->join('iomdms.route_assignments as a', 'a.route_id', '=', 'stop.route_id')->whereIn('a.assign_id', $assignmentIds)
            ->where('s.status', '<>', 'cancelled')->where(fn (Builder $q) => $q->whereColumn('s.week_start_date', 'a.schedule_date')
            ->orWhereExists(fn (Builder $h) => $h->selectRaw('1')->from('iomdms.stock_handovers as offered')
                ->whereColumn('offered.stock_id', 's.stock_id')->whereColumn('offered.route_assignment_id', 'a.assign_id')->whereIn('offered.type', ['company_to_driver', 'driver_to_worker'])))
            ->distinct()->get(['a.assign_id', 's.stock_id', 's.outside_worker_id', 's.planned_quantity']);
        $stockIds = $stopStocks->pluck('stock_id')->merge($stockIds)->unique()->values()->all();
        $stops = DB::table('iomdms.route_assignments as a')->join('iomdms.route_stops as stop', 'stop.route_id', '=', 'a.route_id')
            ->join('iomdms.outside_workers as w', 'w.user_id', '=', 'stop.outside_worker_id')
            ->leftJoin('iomdms.route_stop_visits as visit', fn ($join) => $join->on('visit.route_stop_id', '=', 'stop.stop_id')->on('visit.route_assignment_id', '=', 'a.assign_id'))
            ->whereIn('a.assign_id', $assignmentIds)->orderBy('stop.stop_sequence')->orderBy('stop.stop_id')
            ->select('a.assign_id', 'stop.stop_id', 'stop.stop_sequence', 'w.zone_id')->selectRaw("coalesce(visit.status, 'pending') as status")->get()->groupBy('assign_id');
        $activeAssignments = DB::table('iomdms.route_assignments')->where('delivery_staff_id', $id)->where('status', 'in_progress')->pluck('assign_id')->all();
        $arrivedAssignments = DB::table('iomdms.route_stop_visits as visit')->join('iomdms.route_assignments as a', 'a.assign_id', '=', 'visit.route_assignment_id')
            ->where('a.delivery_staff_id', $id)->where('visit.status', 'arrived')->distinct()->pluck('a.assign_id')->all();
        $items = DB::table('iomdms.stock_items as item')->join('iomdms.net_types as net', 'net.net_type_id', '=', 'item.net_type_id')
            ->join('iomdms.stocks as parent', 'parent.stock_id', '=', 'item.stock_id')->whereIn('item.stock_id', $stockIds)
            ->orderBy('item.unique_net_no')->get(['item.*', 'net.type_name', 'parent.outside_worker_id']);
        $evidence = $this->custody->evidence($items);
        $headers = DB::table('iomdms.stock_handovers')->whereIn('stock_id', $stockIds)->whereIn('route_assignment_id', $assignmentIds)
            ->where('protocol_version', 1)->where(fn (Builder $q) => $q->where(fn (Builder $q) => $q->where('type', 'company_to_driver')->where('to_user_id', $id))
            ->orWhere(fn (Builder $q) => $q->where('type', 'driver_to_worker')->where('from_user_id', $id)))
            ->orderBy('offered_at')->orderBy('handover_id')->get();
        $lines = DB::table('iomdms.stock_handover_items')->whereIn('handover_id', $headers->pluck('handover_id'))->get()->groupBy('handover_id');
        $pending = DB::table('iomdms.stock_handover_items')->whereIn('stock_item_id', $items->pluck('item_id'))
            ->where('verification_required', true)->where('outcome', 'pending')->get(['stock_item_id'])
            ->map(fn (stdClass $line): string => $line->stock_item_id)->values()->all();
        $byStock = $items->groupBy('stock_id');
        $stopReady = StopDeliveryReadiness::summarize($stopStocks, $byStock, $headers, $lines, $evidence, $id);
        $page->setCollection($rows->map(function (stdClass $row) use ($headers, $lines, $byStock, $evidence, $pending, $id, $stops, $activeAssignments, $arrivedAssignments, $stopReady): array {
            $row->stop_delivery_ready = ($stopReady[$row->assign_id.':'.$row->outside_worker_id] ?? false)
                && app(PreviousStockCollection::class)->ready((object) ['assign_id' => $row->assign_id, 'schedule_date' => $row->schedule_date], $row->outside_worker_id);
            $offers = $headers->where('stock_id', $row->stock_id)->where('route_assignment_id', $row->assign_id);
            $ordered = $stops->get($row->assign_id, collect());
            $row->next_stop_id = $this->journeys->next($ordered)?->stop_id;
            $row->preceding_complete = $ordered->filter(fn ($prior) => $prior->stop_sequence < $row->stop_sequence)->every(fn ($prior) => $prior->status === 'completed');
            $row->consistent_journey = $activeAssignments === [$row->assign_id] && array_diff($arrivedAssignments, [$row->assign_id]) === []
                && $ordered->isNotEmpty() && $ordered->pluck('stop_sequence')->all() === range(1, $ordered->count())
                && ! $ordered->contains(fn ($stop) => $stop->zone_id !== $row->zone_id) && $ordered->where('status', 'arrived')->count() <= 1;

            return $this->card($row, $byStock->get($row->stock_id, collect()), $offers, $lines, $evidence, array_values($pending), $id);
        })->filter(fn (array $card): bool => $filters['direction'] === 'receive' || $card['withDriver'] > 0)->values());

        return $selection + ['stocks' => $page, 'today' => app(BusinessClock::class)->today()->toDateString()];
    }

    // Narrow the page before loading custody history. Canonical evidence is checked again after batching.
    private function currentlyHeld(Builder $base, string $driver): void
    {
        $base->whereExists(function (Builder $held) use ($driver): void {
            $held->selectRaw('1')->from('iomdms.stock_items as held_item')->join('iomdms.stock_handover_items as held_line', 'held_line.stock_item_id', '=', 'held_item.item_id')
                ->join('iomdms.stock_handovers as held_header', 'held_header.handover_id', '=', 'held_line.handover_id')
                ->whereColumn('held_item.stock_id', 's.stock_id')->whereColumn('held_header.route_assignment_id', 'a.assign_id')
                ->where('held_header.to_user_id', $driver)->where('held_line.outcome', 'transferred')->whereIn('held_header.status', ['completed', 'partial'])
                ->where('held_header.protocol_version', 1)->where('held_header.type', 'company_to_driver')
                ->where('held_header.receiver_confirmed_by', $driver)->whereNotNull('held_header.receiver_confirmed_at')
                ->where('held_line.verification_required', true)->where('held_line.missing', false)
                ->where('held_line.verified_by', $driver)->whereNotNull('held_line.verified_at')
                ->whereNotExists(fn (Builder $later) => $later->selectRaw('1')->from('iomdms.stock_handover_items as later_line')
                    ->join('iomdms.stock_handovers as later_header', 'later_header.handover_id', '=', 'later_line.handover_id')
                    ->whereColumn('later_line.stock_item_id', 'held_item.item_id')->where('later_line.outcome', 'transferred')
                    ->whereIn('later_header.status', ['completed', 'partial'])->whereColumn('later_header.handover_id', '<>', 'held_header.handover_id')
                    ->whereColumn('later_header.handover_date', '>=', 'held_header.handover_date'));
        });
    }

    /** @param Collection<int, stdClass> $items
     * @param  Collection<int, stdClass>  $offers
     * @param  Collection<string, Collection<int, stdClass>>  $lines
     * @param  array<string, array<string, mixed>>  $evidence
     * @param  list<string>  $pending
     * @return array<string, mixed>
     */
    private function card(stdClass $row, Collection $items, Collection $offers, Collection $lines, array $evidence, array $pending, string $driver): array
    {
        $receiptHistory = [];
        $latest = [];
        $pendingOffers = [];
        foreach ($offers->where('type', 'company_to_driver') as $offer) {
            foreach ($lines->get($offer->handover_id, collect()) as $line) {
                $latest[$line->stock_item_id] = ['header' => $offer, 'line' => $line];
            }
            if (in_array($offer->status, ['completed', 'partial', 'failed'], true) && $offer->receiver_confirmed_at !== null && $offer->receiver_confirmed_by === $driver) {
                $offerLines = $lines->get($offer->handover_id, collect());
                $receiptHistory[] = ['handover_id' => $offer->handover_id, 'status' => $offer->status,
                    'offered' => $offerLines->count(), 'confirmed_at' => $offer->receiver_confirmed_at,
                    'received' => $items->whereIn('item_id', $offerLines->where('outcome', 'transferred')->pluck('stock_item_id'))->pluck('unique_net_no')->values()->all(),
                    'not_received' => $items->whereIn('item_id', $offerLines->where('outcome', 'not_transferred')->where('missing', true)->pluck('stock_item_id'))->pluck('unique_net_no')->values()->all()];
            }
            if ($offer->status === 'pending' && $offer->receiver_confirmed_at === null) {
                $pendingOffers[] = ['handover_id' => $offer->handover_id, 'worker_name' => $row->worker_name,
                    'route_name' => $row->route_name, 'type_name' => $items->pluck('type_name')->unique()->implode(', '),
                    'sender_name' => 'Company', 'offered_at' => $offer->offered_at];
            }
        }
        $received = count(array_filter($latest, fn (array $entry): bool => self::verifiedLine($entry['header'], $entry['line'], $driver)));
        $companyNotReceived = count(array_filter($latest, fn (array $entry): bool => self::notReceivedLine($entry['header'], $entry['line'], $driver)));
        $workerResults = [];
        $workerPending = [];
        foreach ($offers->where('type', 'driver_to_worker')->where('from_user_id', $driver)->where('to_user_id', $row->outside_worker_id) as $offer) {
            foreach ($lines->get($offer->handover_id, collect()) as $line) {
                if ($offer->status === 'pending' && $offer->receiver_confirmed_at === null && $line->outcome === 'pending' && $line->verification_required) {
                    $workerPending[$line->stock_item_id] = true;
                }
                if (self::confirmedOutcome($offer, $line, $row->outside_worker_id)) {
                    $workerResults[$line->stock_item_id] = $line->outcome;
                }
            }
        }
        $held = $delivered = $awaitingWorker = $workerNotReceived = $needsReview = 0;
        $deliveryItems = [];
        $now = CarbonImmutable::now(Stock::BUSINESS_TIMEZONE);
        $active = $row->journey_status === 'in_progress' && $row->schedule_date === app(BusinessClock::class)->today()->toDateString()
            && $row->started_at !== null && CarbonImmutable::parse($row->started_at)->lessThanOrEqualTo($now)
            && $row->finished_at === null && $row->owner_delivery_staff_id === $driver && $row->consistent_journey;
        foreach ($items as $item) {
            $state = $evidence[$item->item_id];
            if ($state['state'] === 'needs_review' || $state['hasUnscopedTransfer']) {
                $needsReview++;

                continue;
            }
            if ($state['dispatchAssignment'] === $row->assign_id && $state['holderKind'] === 'worker' && $state['holder'] === $row->outside_worker_id && $state['deliveredAt'] !== null && ($workerResults[$item->item_id] ?? null) === 'transferred') {
                $delivered++;
            }
            if ($state['holderKind'] !== 'driver' || $state['holder'] !== $driver || $state['holdingAssignment'] !== $row->assign_id) {
                continue;
            }
            $held++;
            if (($workerResults[$item->item_id] ?? null) === 'not_transferred') {
                $workerNotReceived++;
            }
            if (in_array($item->item_id, $pending, true)) {
                if (isset($workerPending[$item->item_id])) {
                    $awaitingWorker++;
                }

                continue;
            }
            $snapshot = $active && $row->visit_status === 'arrived' && $row->visit_id !== null && $row->next_stop_id === $row->stop_id
                ? TransferEligibility::snapshot(TransferOperation::Deliver, $item, $state, $row->assign_id, $driver, $now) : null;
            if ($snapshot !== null) {
                $deliveryItems[] = ['item_id' => $item->item_id, 'net' => $item->unique_net_no, 'type' => $item->type_name,
                    'custody' => 'With you (verified)', 'eligible' => true, 'status' => $item->status, 'progress' => (int) $item->progress_percent,
                    'classification' => $snapshot['classification'], 'last_collection_outcome' => null, 'operations' => ['delivery' => $snapshot['classification']]];
            }
        }

        return ['stock_id' => $row->stock_id, 'assignment_id' => $row->assign_id, 'worker_name' => $row->worker_name,
            'employee_code' => $row->employee_code, 'route_name' => $row->route_name, 'schedule_date' => $row->schedule_date,
            'type_name' => $items->pluck('type_name')->unique()->implode(', '), 'total' => $items->count(), 'received' => $received,
            'missing' => max(0, $items->count() - $received), 'withDriver' => $held, 'delivered' => $delivered,
            'awaitingWorker' => $awaitingWorker, 'workerNotReceived' => $workerNotReceived, 'needsReview' => $needsReview,
            'companyNotReceived' => $companyNotReceived, 'receiptHistory' => $receiptHistory, 'pendingOffers' => $pendingOffers, 'deliveryItems' => $deliveryItems,
            'visit_id' => $row->visit_id, 'journey_status' => $row->journey_status,
            'stop' => ['stop_id' => $row->stop_id, 'visit_id' => $row->visit_id, 'worker_name' => $row->worker_name,
                'stop_sequence' => (int) $row->stop_sequence, 'status' => $row->visit_status ?? 'pending'],
            'canArrive' => $active && $row->next_stop_id === $row->stop_id && in_array($row->visit_status, [null, 'pending'], true),
            'stopDeliveryReady' => $active && $row->visit_status === 'arrived' && $row->stop_delivery_ready && $row->preceding_complete && $row->next_stop_id === $row->stop_id,
            'canDepart' => $active && $row->visit_status === 'arrived'];
    }

    public static function confirmedOutcome(stdClass $header, stdClass $line, string $receiver): bool
    {
        return in_array((int) $header->protocol_version, [1, 2, 3], true) && $header->to_user_id === $receiver
            && in_array($header->status, ['completed', 'partial', 'failed'], true)
            && $header->receiver_confirmed_by === $receiver && $header->receiver_confirmed_at !== null
            && $line->verification_required && $line->verified_by === $receiver && $line->verified_at !== null
            && CarbonImmutable::parse($line->verified_at)->equalTo(CarbonImmutable::parse($header->receiver_confirmed_at))
            && (($line->outcome === 'transferred' && ! $line->missing) || ($line->outcome === 'not_transferred' && $line->missing));
    }

    public static function notReceivedLine(stdClass $header, stdClass $line, string $receiver): bool
    {
        return $header->type === 'company_to_driver' && self::confirmedOutcome($header, $line, $receiver)
            && $line->outcome === 'not_transferred';
    }

    public static function verifiedLine(stdClass $header, stdClass $line, string $driver): bool
    {
        return (int) $header->protocol_version === 1 && $header->type === 'company_to_driver' && $header->to_user_id === $driver
            && in_array($header->status, ['completed', 'partial'], true) && $header->receiver_confirmed_by === $driver
            && $header->receiver_confirmed_at !== null && $line->verification_required && $line->outcome === 'transferred'
            && ! $line->missing && $line->verified_by === $driver && $line->verified_at !== null;
    }

    public static function scopeToDriver(Builder $query, string $driver): Builder
    {
        return $query->where('a.delivery_staff_id', $driver)->where('r.status', 'approved')->where('a.status', '<>', 'cancelled');
    }
}
