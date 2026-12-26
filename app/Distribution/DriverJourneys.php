<?php

namespace App\Distribution;

use App\BusinessClock;
use App\UserRole;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class DriverJourneys
{
    /** @return list<array{latitude: float, longitude: float}> */
    public function directionPoints(Request $request, string $id): array
    {
        $actor = app(ReceiverVerification::class)->actor($request);
        abort_unless($actor->supportedRole() === UserRole::Driver, 403);
        $query = DB::table('iomdms.route_assignments as a')->join('iomdms.routes as r', 'r.route_id', '=', 'a.route_id');
        DriverHandovers::scopeToDriver($query, $actor->getKey());
        $route = $query->where('a.assign_id', $id)->whereIn('a.status', ['scheduled', 'in_progress', 'completed'])->first(['a.route_id', 'r.zone_id', 'a.status']);
        abort_unless($route !== null, 404);
        $stops = app(RouteExecution::class)->stops($id, $route->route_id)->addSelect('worker.latitude', 'worker.longitude')->get();
        abort_if($stops->contains(fn ($stop) => $stop->zone_id !== $route->zone_id), 403);
        if ($stops->isEmpty() || $stops->pluck('stop_sequence')->all() !== range(1, $stops->count())
            || $stops->contains(fn ($stop) => $stop->latitude === null || $stop->longitude === null)) {
            throw ValidationException::withMessages(['location' => 'The approved stop order or Worker manufacturing locations need review.']);
        }
        if ($route->status === 'completed') {
            $points = [SupervisorRoutePlanning::COMPANY, ...$stops->map(fn ($stop): array => ['latitude' => (float) $stop->latitude, 'longitude' => (float) $stop->longitude])->all()];
            if (app(CompanyStockReturn::class)->read((object) ['assign_id' => $id, 'route_id' => $route->route_id, 'delivery_staff_id' => $actor->getKey()])['totals']['collected'] > 0) {
                $points[] = SupervisorRoutePlanning::COMPANY;
            }

            return $points;
        }
        $current = app(RouteExecution::class)->next($stops);
        if ($current === null) {
            if ($stops->where('status', 'completed')->count() !== $stops->count()) {
                throw ValidationException::withMessages(['location' => 'The stop sequence needs review.']);
            }

            if (app(CompanyStockReturn::class)->read((object) ['assign_id' => $id, 'route_id' => $route->route_id, 'delivery_staff_id' => $actor->getKey()])['totals']['collected'] > 0) {
                $last = $stops->last();

                return [['latitude' => (float) $last->latitude, 'longitude' => (float) $last->longitude], SupervisorRoutePlanning::COMPANY];
            }

            return [];
        }
        $previous = $stops->filter(fn ($stop) => $stop->stop_sequence < $current->stop_sequence)->last();
        $points = [$previous === null ? SupervisorRoutePlanning::COMPANY : ['latitude' => (float) $previous->latitude, 'longitude' => (float) $previous->longitude]];
        $points[] = ['latitude' => (float) $current->latitude, 'longitude' => (float) $current->longitude];

        return $points;
    }

    /** @return array<string, mixed> */
    public function index(Request $request, bool $completedMap = false): array
    {
        $actor = app(ReceiverVerification::class)->actor($request);
        abort_unless($actor->supportedRole() === UserRole::Driver, 403);
        $routes = DB::table('iomdms.route_assignments as a')->join('iomdms.routes as r', 'r.route_id', '=', 'a.route_id')
            ->join('iomdms.zones as z', 'z.zone_id', '=', 'r.zone_id')->join('iomdms.vehicles as v', 'v.vehicle_id', '=', 'a.vehicle_id');
        DriverHandovers::scopeToDriver($routes, $actor->getKey());
        $rows = $routes->orderByDesc('a.schedule_date')->orderBy('a.assign_id')->get(['a.*', 'r.route_name', 'r.zone_id', 'z.delivery_day', 'v.number as vehicle_number']);
        $weeks = app(DriverHandoverWeeks::class);
        $selection = $weeks->withRoutes($weeks->resolve($request, $rows), $rows);
        $selected = $rows->firstWhere('assign_id', $selection['filters']['assignment']);
        if ($selected !== null) {
            $stops = app(RouteExecution::class)->stops($selected->assign_id, $selected->route_id)
                ->addSelect('worker.latitude', 'worker.longitude')->get();
            abort_if($stops->contains(fn ($stop) => $stop->zone_id !== $selected->zone_id), 403);
            $stockRows = DB::table('iomdms.stocks')->whereIn('outside_worker_id', $stops->pluck('outside_worker_id'))
                ->whereDate('week_start_date', $selected->schedule_date)->whereIn('status', ['nets_assigned', 'in_progress', 'completed'])->get();
            $items = DB::table('iomdms.stock_items')->whereIn('stock_id', $stockRows->pluck('stock_id'))->get(['item_id', 'stock_id']);
            $lines = CompanyReceiptFinalization::verifiedLines()->where('h.route_assignment_id', $selected->assign_id)->where('h.to_user_id', $actor->getKey())
                ->get(['h.stock_id', 'line.stock_item_id', 'line.outcome']);
            $pending = DB::table('iomdms.stock_handovers')->where('route_assignment_id', $selected->assign_id)->where('to_user_id', $actor->getKey())
                ->where('type', 'company_to_driver')->where('status', 'pending')->pluck('stock_id')->all();
            $stops = $stops->map(function ($stop) use ($stockRows, $items, $lines, $pending) {
                $stocks = $stockRows->where('outside_worker_id', $stop->outside_worker_id);
                $ids = $items->whereIn('stock_id', $stocks->pluck('stock_id'))->pluck('item_id')->all();
                $results = $lines->whereIn('stock_id', $stocks->pluck('stock_id'))->unique('stock_item_id');
                $stop->stock_id = $stocks->first()?->stock_id;
                $stop->receipt_status = $ids !== [] && count($ids) === $results->count() && array_intersect($stocks->pluck('stock_id')->all(), $pending) === []
                    ? ($results->where('outcome', 'not_transferred')->isNotEmpty() ? 'Partially Verified' : 'Verified') : 'Pending';

                return $stop;
            });
            $outstanding = CompanyReceiptFinalization::outstandingRoutes([$selected->assign_id]);
            $offers = DB::table('iomdms.stock_handovers')->where('route_assignment_id', $selected->assign_id)->where('type', 'company_to_driver')
                ->where('protocol_version', 1)->where('to_user_id', $actor->getKey())->get();
            $offerLines = DB::table('iomdms.stock_handover_items')->whereIn('handover_id', $offers->pluck('handover_id'))->get();
            $today = app(BusinessClock::class)->today()->toDateString();
            $conflict = DB::table('iomdms.route_assignments')->where('assign_id', '<>', $selected->assign_id)->where('status', 'in_progress')
                ->where(fn ($q) => $q->where('delivery_staff_id', $actor->getKey())->orWhere('vehicle_id', $selected->vehicle_id))->exists();
            $vehicleReady = DB::table('iomdms.vehicles')->where('vehicle_id', $selected->vehicle_id)->where('owner_delivery_staff_id', $actor->getKey())->where('status', 'available')->exists();
            $driverZone = DB::table('iomdms.delivery_staff')->where('user_id', $actor->getKey())->value('zone_id');
            $onLeave = DB::table('iomdms.driver_leave_requests')->where('delivery_staff_id', $actor->getKey())->where('status', 'approved')
                ->whereDate('start_date', '<=', $selected->schedule_date)->whereDate('end_date', '>=', $selected->schedule_date)->exists();
            $ordered = $stops->isNotEmpty() && $stops->pluck('stop_sequence')->all() === range(1, $stops->count())
                && ! $stops->contains(fn ($stop) => $stop->status !== 'pending');
            $receiptsFinal = ! ($outstanding[$selected->assign_id] ?? true) && DriverReceiptReadiness::ready($offers, $offerLines, $actor->getKey());
            $selected->lock_reason = match (true) {
                $selected->status !== 'scheduled' => $selected->status === 'in_progress' ? null : 'Journey is not scheduled.',
                $selected->schedule_date !== $today => 'Scheduled for '.CarbonImmutable::parse($selected->schedule_date)->format('j M Y'),
                app(BusinessClock::class)->writeBlockReason() !== null => app(BusinessClock::class)->writeBlockReason(),
                $selected->started_at !== null || $selected->finished_at !== null => 'Journey state requires review.',
                $conflict => 'Another journey is already active.',
                ! $vehicleReady => 'Assigned vehicle is unavailable.',
                $onLeave => 'Driver leave covers this date.',
                ! $ordered => 'Stop order or visit state requires review.',
                $driverZone !== $selected->zone_id => 'Driver zone does not match this route.',
                ! $receiptsFinal => 'Finalize all required Company receipts.',
                default => null,
            };
            $selected->can_start = $selected->status === 'scheduled' && $selected->lock_reason === null;
            $selected->completed_stops = $stops->where('status', 'completed')->count();
            $selection['companyReturn'] = app(CompanyStockReturn::class)->read($selected);
            $selected->can_finish = $selected->status === 'in_progress' && $stops->isNotEmpty() && $selected->completed_stops === $stops->count()
                && $selection['companyReturn']['settled'] && $stops->every(fn ($stop): bool => app(PreviousStockCollection::class)->ready($selected, $stop->outside_worker_id)
                    && app(StopDeliveryReadiness::class)->forWorker($selected, $stop->outside_worker_id, $actor->getKey(), lock: false));
            $selected->current_stop = app(RouteExecution::class)->next($stops)?->stop_id;
            $selected->collected_quantity = DB::table('iomdms.stock_handovers as h')->join('iomdms.stock_handover_items as l', 'l.handover_id', '=', 'h.handover_id')
                ->where('h.route_assignment_id', $selected->assign_id)->where('h.type', 'worker_to_driver')->where('h.protocol_version', 2)
                ->whereIn('h.status', ['completed', 'partial'])->where('l.outcome', 'transferred')->count();
            if ($selected->status === 'completed' && ! $completedMap) {
                foreach ($stops as $stop) {
                    $stop->latitude = null;
                    $stop->longitude = null;
                }
            }
            $selection['stops'] = $stops;
        } else {
            $selection['stops'] = [];
            $selection['companyReturn'] = null;
        }

        // Do not serialize assignment finance/agreement fields or other internal columns.
        $selection['routes'] = array_map(fn ($row) => array_intersect_key($row, array_flip(['assign_id', 'route_name', 'schedule_date', 'vehicle_number', 'delivery_day', 'status'])), $selection['routes']);
        $selection['selectedRoute'] = $selected === null ? null : array_intersect_key((array) $selected, array_flip(['assign_id', 'route_name', 'schedule_date', 'vehicle_number', 'status', 'can_start', 'can_finish', 'lock_reason', 'completed_stops', 'current_stop', 'started_at', 'finished_at', 'collected_quantity']));

        return $selection + ['company' => SupervisorRoutePlanning::COMPANY, 'today' => app(BusinessClock::class)->today()->toDateString(),
            'simulationAllowed' => app(DriverStopArrival::class)->simulationAllowed()];
    }
}
