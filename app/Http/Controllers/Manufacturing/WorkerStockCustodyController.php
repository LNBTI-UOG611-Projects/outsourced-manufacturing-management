<?php

namespace App\Http\Controllers\Manufacturing;

use App\BusinessClock;
use App\Distribution\DriverHandovers;
use App\Distribution\DriverHandoverWeeks;
use App\Distribution\PreviousStockCollection;
use App\Distribution\ReceiverVerification;
use App\Http\Controllers\Controller;
use App\Manufacturing\DeliveryStockPlanning;
use App\Manufacturing\ProductionMonitoring;
use App\Manufacturing\WorkerItemCustody;
use App\UserRole;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class WorkerStockCustodyController extends Controller
{
    public function index(Request $request, ReceiverVerification $receipts, WorkerItemCustody $custody, ProductionMonitoring $monitoring): Response
    {
        abort_unless($request->user()?->supportedRole() === UserRole::Worker, 403);

        return Inertia::render('worker/stock-custody', $monitoring->snapshot(fn (): array => $this->read($request, $receipts, $custody)));
    }

    /** @return array<string, mixed> */
    private function read(Request $request, ReceiverVerification $receipts, WorkerItemCustody $custody): array
    {
        $worker = $receipts->actor($request);
        abort_unless($worker->supportedRole() === UserRole::Worker, 403);
        $collections = app(PreviousStockCollection::class)->workerContexts($worker->getKey());
        $day = (int) DB::table('iomdms.outside_workers as w')->join('iomdms.zones as z', 'z.zone_id', '=', 'w.zone_id')->where('w.user_id', $worker->getKey())->value('z.delivery_day');
        $stocks = DB::table('iomdms.stocks as s')->leftJoin('iomdms.net_types as n', 'n.net_type_id', '=', 's.net_type_id')
            ->where('s.outside_worker_id', $worker->getKey())->where('s.status', '<>', 'cancelled')->orderByDesc('s.week_start_date')->orderBy('s.stock_id')
            ->get(['s.stock_id', 's.outside_worker_id', 's.week_start_date', 's.planned_quantity', 'n.type_name']);
        // Reuse the same exclusive-end delivery-week boundaries and private business clock as Drivers.
        $selection = app(DriverHandoverWeeks::class)->resolve($request, $stocks->map(fn ($s) => (object) ['delivery_day' => $day, 'schedule_date' => $s->week_start_date]));
        $upcoming = app(DeliveryStockPlanning::class)->upcoming($day, app(BusinessClock::class)->today());
        $periods = $selection['periods'][$day] ?? ['current' => ['start' => CarbonImmutable::parse($upcoming['start'])->subWeek()->toDateString(), 'end' => $upcoming['start']], 'upcoming' => $upcoming];
        $filters = array_intersect_key($selection['filters'], array_flip(['week', 'week_start']));
        $period = match ($filters['week']) {
            'current', 'upcoming' => $periods[$filters['week']],
            'previous' => $filters['week_start'] === '' ? null : ['start' => $filters['week_start'], 'end' => CarbonImmutable::parse($filters['week_start'])->addWeek()->toDateString()],
            default => null,
        };
        $outgoing = DB::table('iomdms.stock_handovers as h')->join('iomdms.route_assignments as a', 'a.assign_id', '=', 'h.route_assignment_id')
            ->join('iomdms.routes as r', 'r.route_id', '=', 'a.route_id')->join('iomdms.system_users as driver', 'driver.user_id', '=', 'h.to_user_id')
            ->leftJoin('iomdms.route_stop_visits as v', 'v.visit_id', '=', 'h.route_stop_visit_id')->leftJoin('iomdms.route_stops as stop', 'stop.stop_id', '=', 'v.route_stop_id')
            ->whereIn('h.stock_id', $stocks->pluck('stock_id'))->where('h.from_user_id', $worker->getKey())->where('h.type', 'worker_to_driver')
            ->whereColumn('a.delivery_staff_id', 'h.to_user_id')->where('driver.role', UserRole::Driver->value)
            ->orderBy('h.handover_date')->orderBy('h.handover_id')
            ->get(['h.*', 'driver.name as driver_name', 'r.route_name', 'r.status as route_status', 'a.schedule_date', 'a.status as assignment_status', 'v.route_assignment_id as visit_assignment_id', 'stop.outside_worker_id as visit_worker_id']);
        $collectionStocks = $period === null || $filters['week'] === 'previous' ? [] : $outgoing->filter(fn ($h): bool => $h->schedule_date >= $period['start'] && $h->schedule_date < $period['end'])->pluck('stock_id')->all();
        $filtered = $stocks->filter(fn ($s): bool => $filters['week'] === 'all' || ($period !== null && $s->week_start_date >= $period['start'] && $s->week_start_date < $period['end']) || in_array($s->stock_id, $collectionStocks, true))->values();
        $page = (int) $request->query('page', 1);
        $pager = new LengthAwarePaginator($filtered->forPage($page, 12)->values(), $filtered->count(), 12, $page, ['path' => $request->url()]);
        $pager->appends(array_filter($filters));
        $stockIds = $pager->getCollection()->pluck('stock_id')->all();
        $items = DB::table('iomdms.stock_items as i')->join('iomdms.net_types as n', 'n.net_type_id', '=', 'i.net_type_id')
            ->join('iomdms.stocks as s', 's.stock_id', '=', 'i.stock_id')->whereIn('i.stock_id', $stockIds)->where('s.outside_worker_id', $worker->getKey())
            ->orderBy('i.unique_net_no')->get(['i.item_id', 'i.stock_id', 'i.completed_at', 'i.unique_net_no', 'i.net_type_id', 'i.status', 'i.progress_percent', 's.outside_worker_id', 'n.type_name']);
        $evidence = $custody->evidence($items);
        $byStock = $items->groupBy('stock_id');
        $offers = DB::table('iomdms.stock_handovers as h')->join('iomdms.system_users as d', 'd.user_id', '=', 'h.from_user_id')
            ->join('iomdms.route_assignments as a', 'a.assign_id', '=', 'h.route_assignment_id')->join('iomdms.routes as r', 'r.route_id', '=', 'a.route_id')
            ->whereIn('h.stock_id', $stockIds)->where('h.to_user_id', $worker->getKey())->where('h.type', 'driver_to_worker')->where('h.protocol_version', 1)
            ->orderBy('h.offered_at')->orderBy('h.handover_id')->get(['h.*', 'd.name as driver_name', 'r.route_name', 'a.schedule_date']);
        $lines = DB::table('iomdms.stock_handover_items as l')->join('iomdms.stock_items as i', 'i.item_id', '=', 'l.stock_item_id')
            ->whereIn('l.handover_id', $offers->pluck('handover_id'))->orderBy('i.unique_net_no')->get(['l.*', 'i.unique_net_no'])->groupBy('handover_id');
        $pending = collect($receipts->pending($request));
        $outgoing = $outgoing->whereIn('stock_id', $stockIds);
        $collectionLines = DB::table('iomdms.stock_handover_items as line')->join('iomdms.stock_items as i', 'i.item_id', '=', 'line.stock_item_id')
            ->join('iomdms.stock_handovers as h', 'h.handover_id', '=', 'line.handover_id')->whereColumn('i.stock_id', 'h.stock_id')
            ->whereIn('line.handover_id', $outgoing->pluck('handover_id'))->orderBy('i.unique_net_no')->get(['line.*', 'i.unique_net_no'])->groupBy('handover_id');
        $issues = DB::table('iomdms.stock_item_discrepancies as d')->join('iomdms.stock_items as i', 'i.item_id', '=', 'd.stock_item_id')
            ->whereIn('i.stock_id', $stockIds)->where('d.status', 'open')->orderByDesc('d.reported_at')->get(['i.stock_id', 'i.unique_net_no', 'd.stock_item_id', 'd.category', 'd.description', 'd.reported_at', 'd.status'])->groupBy('stock_id');
        $pager->setCollection($pager->getCollection()->map(function ($stock) use ($worker, $offers, $lines, $byStock, $evidence, $pending, $outgoing, $collectionLines, $issues, $periods, $collections): array {
            $stockOffers = $offers->where('stock_id', $stock->stock_id);
            $stockItems = $byStock->get($stock->stock_id, collect());
            $offered = $awaiting = $latest = $receiptTimes = [];
            $history = [];
            foreach ($stockOffers as $offer) {
                $offerLines = $lines->get($offer->handover_id, collect());
                $verified = [];
                foreach ($offerLines as $line) {
                    $offered[$line->stock_item_id] = true;
                    if ($offer->status === 'pending' && $offer->receiver_confirmed_at === null && $line->verification_required && $line->outcome === 'pending') {
                        $awaiting[$line->stock_item_id] = true;
                    }
                    if (DriverHandovers::confirmedOutcome($offer, $line, $worker->getKey())) {
                        $latest[$line->stock_item_id] = $line->outcome;
                        $receiptTimes[$line->stock_item_id] = $offer->receiver_confirmed_at;
                        $verified[] = $line;
                    }
                }
                if ($verified !== [] && count($verified) === $offerLines->count()) {
                    $verified = collect($verified);
                    $history[] = ['handover_id' => $offer->handover_id, 'status' => $offer->status, 'driver_name' => $offer->driver_name,
                        'offered_at' => $offer->offered_at, 'receiver_confirmed_at' => $offer->receiver_confirmed_at,
                        'schedule_date' => $offer->schedule_date,
                        'received' => $verified->where('outcome', 'transferred')->pluck('unique_net_no')->values()->all(),
                        'not_received' => $verified->where('outcome', 'not_transferred')->pluck('unique_net_no')->values()->all()];
                }
            }
            $held = $needsReview = $withDriver = $atCompany = $collected = 0;
            foreach ($stockItems as $item) {
                $state = $evidence[$item->item_id];
                $confirmedDelivery = isset($receiptTimes[$item->item_id]) && $state['deliveredAt'] !== null
                    && CarbonImmutable::parse($receiptTimes[$item->item_id])->equalTo(CarbonImmutable::parse($state['deliveredAt']));
                if ($state['state'] === 'needs_review' || $state['hasUnscopedTransfer']) {
                    $needsReview++;
                } elseif ($confirmedDelivery && ($latest[$item->item_id] ?? null) === 'transferred' && $state['worker_state'] === 'with_worker' && $state['holderKind'] === 'worker' && $state['holder'] === $worker->getKey()) {
                    $held++;
                } elseif ($confirmedDelivery && ($latest[$item->item_id] ?? null) === 'transferred' && $state['collectedAt'] !== null && $state['collectionConfirmed']) {
                    $collected++;
                    $withDriver += (int) ($state['holderKind'] === 'driver');
                    $atCompany += (int) ($state['holderKind'] === 'company' && $state['companyReceiptConfirmed']);
                    $needsReview += (int) ($state['holderKind'] === 'company' && ! $state['companyReceiptConfirmed']);
                } elseif (($latest[$item->item_id] ?? null) === 'transferred') {
                    $needsReview++;
                }
            }
            $notReceived = count(array_filter($latest, fn ($outcome, $id): bool => $outcome === 'not_transferred' && ! isset($awaiting[$id]), ARRAY_FILTER_USE_BOTH));
            $received = count(array_filter($latest, fn ($outcome): bool => $outcome === 'transferred'));
            $pendingDriver = [];
            $collectionHistory = [];
            foreach ($outgoing->where('stock_id', $stock->stock_id) as $offer) {
                $confirmed = $unreceived = $unverified = $awaitingDriver = [];
                $validAssignment = $offer->route_status === 'approved' && in_array($offer->assignment_status, ['scheduled', 'in_progress'], true)
                    && $offer->visit_assignment_id === $offer->route_assignment_id && $offer->visit_worker_id === $worker->getKey();
                foreach ($collectionLines->get($offer->handover_id, collect()) as $line) {
                    $state = $evidence[$line->stock_item_id];
                    if ($offer->status === 'pending' && $offer->receiver_confirmed_at === null && $line->outcome === 'pending') {
                        $awaitingDriver[] = $line->unique_net_no;
                        if ($validAssignment && in_array((int) $offer->protocol_version, [1, 2], true) && $line->verification_required && $state['worker_state'] === 'with_worker' && $state['holder'] === $worker->getKey() && ! $state['hasUnscopedTransfer']) {
                            $pendingDriver[$line->stock_item_id] = true;
                        }
                    } elseif ($state['state'] !== 'needs_review' && ! $state['hasUnscopedTransfer'] && (DriverHandovers::confirmedOutcome($offer, $line, $offer->to_user_id)
                        || ($line->outcome === 'transferred' && $state['collectionConfirmed'] && $state['collectedAt'] !== null && CarbonImmutable::parse($state['collectedAt'])->equalTo(CarbonImmutable::parse($offer->handover_date))))) {
                        if ($line->outcome === 'transferred') {
                            $confirmed[] = $line->unique_net_no;
                        } else {
                            $unreceived[] = $line->unique_net_no;
                        }
                    } else {
                        $unverified[] = $line->unique_net_no;
                    }
                }
                $collectionHistory[] = ['handover_id' => $offer->handover_id, 'status' => $offer->status, 'driver_name' => $offer->driver_name,
                    'route_name' => $offer->route_name, 'schedule_date' => $offer->schedule_date, 'offered_at' => $offer->offered_at ?? $offer->handover_date,
                    'receiver_confirmed_at' => $offer->receiver_confirmed_at ?? ($confirmed !== [] ? $offer->handover_date : null),
                    'received' => $confirmed, 'not_received' => $unreceived, 'pending' => $awaitingDriver, 'unverified' => $unverified];
            }
            $manufacturing = array_fill_keys(['not_started', 'in_progress', 'completed', 'verified', 'partially_completed', 'not_manufactured', 'cancelled', 'problem_reported'], 0);
            $open = $issues->get($stock->stock_id, collect());
            foreach ($stockItems as $item) {
                if (($latest[$item->item_id] ?? null) !== 'transferred') {
                    continue;
                }
                if ($open->where('stock_item_id', $item->item_id)->where('category', 'manufacturing_defect')->isNotEmpty()) {
                    $manufacturing['problem_reported']++;
                } elseif (in_array($item->status, ['planned', 'in_progress'], true) && (int) $item->progress_percent === 0) {
                    $manufacturing['not_started']++;
                } else {
                    $manufacturing[$item->status]++;
                }
            }

            return ['stock_id' => $stock->stock_id, 'type_name' => $stockItems->pluck('type_name')->unique()->implode(', ') ?: ($stock->type_name ?? 'NET stock'),
                'delivery_week' => $stock->week_start_date, 'schedule_date' => $stockOffers->last()->schedule_date ?? $stock->week_start_date,
                'planned_quantity' => (int) $stock->planned_quantity, 'offered' => count($offered), 'withWorker' => $held,
                'awaitingWorker' => count($awaiting), 'notReceived' => $notReceived, 'needsReview' => $needsReview,
                'received' => $received, 'withDriver' => $withDriver, 'atCompany' => $atCompany, 'collected' => $collected, 'pendingDriver' => count($pendingDriver),
                'isPreviousWeek' => $stock->week_start_date < $periods['current']['start'], 'collectionAvailable' => isset($collections[$stock->stock_id]),
                'collection' => $collections[$stock->stock_id] ?? null,
                'manufacturing' => $manufacturing, 'openDiscrepancies' => $open->map(fn ($issue): array => (array) $issue)->values()->all(),
                'collectionHistory' => array_reverse($collectionHistory),
                'pendingOffers' => $pending->where('stock_id', $stock->stock_id)->values()->all(), 'receiptHistory' => array_reverse($history)];
        }));

        return ['filters' => $filters, 'periods' => $periods, 'previousWeeks' => $selection['previousWeeks'], 'stocks' => $pager->toArray()];
    }
}
