<?php

namespace App\Http\Controllers;

use App\Actions\StaffOnboarding;
use App\Distribution\ReceiverVerification;
use App\Distribution\RouteExecution;
use App\UserRole;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use stdClass;

class DriverRouteWorkspaceController extends Controller
{
    private const STATUSES = ['scheduled', 'in_progress', 'completed', 'cancelled'];

    public function start(Request $request, string $assignment): RedirectResponse
    {
        $request->validate(['confirmed' => ['required', 'accepted']]);
        app(RouteExecution::class)->start($request, $assignment);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Route started. Record arrival before offering NETs to a Worker.']);

        return to_route('driver.stock-route.index', ['assignment' => $assignment]);
    }

    public function dashboard(Request $request): Response
    {
        $scope = $this->journeys($request);
        $today = now()->toDateString();
        $counts = (clone $scope)->selectRaw(
            "count(*) filter (where a.schedule_date = ? and a.status <> 'cancelled') as today, count(*) filter (where a.status = 'scheduled' and a.schedule_date > ?) as upcoming, count(*) filter (where a.status = 'in_progress') as active",
            [$today, $today],
        )->first();
        $todayJourneys = $this->summary((clone $scope)->where('a.schedule_date', $today)->where('a.status', '<>', 'cancelled'))
            ->orderBy('a.assign_id')->limit(5)->get();
        $upcoming = $this->summary((clone $scope)->where('a.status', 'scheduled')->where('a.schedule_date', '>', $today))
            ->orderBy('a.schedule_date')->orderBy('a.assign_id')->first();
        $priority = $this->summary($scope)->where(fn (Builder $q) => $q->where('a.status', 'in_progress')
            ->orWhere(fn (Builder $q) => $q->where('a.status', 'scheduled')->where('a.schedule_date', '>=', $today)))
            ->orderByRaw("case when a.status = 'in_progress' then 0 else 1 end")
            ->orderBy('a.schedule_date')->orderBy('a.assign_id')->first();

        return Inertia::render('driver/dashboard', [
            'pendingStockReceipts' => fn (): array => StaffOnboarding::ready($request->user(), 'completed')
                ? app(ReceiverVerification::class)->pending($request) : [],
            'today' => $today, 'counts' => $counts, 'todayJourneys' => $todayJourneys,
            'upcoming' => $upcoming, 'priority' => $priority,
        ]);
    }

    public function index(Request $request): Response
    {
        $scope = $this->journeys($request);
        $data = $request->validate(['date' => ['nullable', 'date_format:Y-m-d'], 'status' => ['nullable', Rule::in(self::STATUSES)]]);
        $filters = ['date' => $data['date'] ?? '', 'status' => $data['status'] ?? ''];
        $journeys = $this->summary($scope)
            ->when($filters['date'] !== '', fn (Builder $q) => $q->where('a.schedule_date', $filters['date']))
            ->when($filters['status'] !== '', fn (Builder $q) => $q->where('a.status', $filters['status']))
            ->orderByDesc('a.schedule_date')->orderBy('a.assign_id')->paginate(12)->appends(array_filter($filters));

        return Inertia::render('driver/routes', ['journeys' => $journeys, 'filters' => $filters, 'today' => now()->toDateString()]);
    }

    public function show(Request $request, string $assignment): Response
    {
        // One PostgreSQL statement binds assignment ownership, status, stops and visits to the same snapshot.
        $stops = DB::table('iomdms.route_stops as s')
            ->join('iomdms.outside_workers as w', 'w.user_id', '=', 's.outside_worker_id')
            ->join('iomdms.system_users as u', 'u.user_id', '=', 'w.user_id')
            ->leftJoin('iomdms.route_stop_visits as visit', function ($join): void {
                $join->on('visit.route_stop_id', '=', 's.stop_id')->on('visit.route_id', '=', 's.route_id')
                    ->whereColumn('visit.route_assignment_id', 'a.assign_id');
            })->whereColumn('s.route_id', 'a.route_id')
            ->selectRaw(<<<'SQL'
                coalesce(jsonb_agg(
                    jsonb_build_object('sequence', s.stop_sequence, 'name', u.name,
                        'visitStatus', visit.status, 'arrivedAt', visit.arrived_at, 'departedAt', visit.departed_at)
                    || case when a.status in ('scheduled', 'in_progress') then
                        jsonb_build_object('address', w.address, 'latitude', w.latitude, 'longitude', w.longitude)
                        else '{}'::jsonb end
                    order by s.stop_sequence nulls last, s.stop_id
                ), '[]'::jsonb)
                SQL);
        $row = $this->summary($this->journeys($request))->where('a.assign_id', $assignment)
            ->addSelect('a.started_at', 'a.finished_at', 'r.status as route_status')
            ->selectRaw('(v.owner_delivery_staff_id = a.delivery_staff_id) as vehicle_matches')
            ->selectSub($stops, 'stop_data')->first();
        abort_if($row === null, 404);
        $ordered = $this->orderedStops($row);
        $warnings = [];
        if ($ordered === []) {
            $warnings[] = 'This route has no saved stops.';
        } elseif (array_column($ordered, 'sequence') !== range(1, count($ordered))) {
            $warnings[] = 'The saved stop order is incomplete or out of sequence.';
        }
        if (collect($ordered)->contains(fn (array $stop): bool => array_key_exists('latitude', $stop) && ($stop['latitude'] === null || $stop['longitude'] === null))) {
            $warnings[] = 'One or more Workers have missing registered coordinates.';
        }
        if (! $row->vehicle_matches || $row->route_status !== 'approved') {
            $warnings[] = 'The recorded vehicle ownership or route approval needs review.';
        }

        foreach (['started_at', 'finished_at'] as $field) {
            if ($row->$field !== null) {
                $row->$field = Carbon::parse($row->$field)->utc()->toISOString();
            }
        }
        unset($row->stop_data, $row->vehicle_matches, $row->route_status);

        return Inertia::render('driver/route-details', [
            'journey' => $row, 'stops' => $ordered, 'warnings' => $warnings, 'today' => now()->toDateString(),
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function orderedStops(stdClass $row): array
    {
        return json_decode($row->stop_data, true, flags: JSON_THROW_ON_ERROR);
    }

    private function journeys(Request $request): Builder
    {
        $driver = $request->user();
        abort_unless($driver->supportedRole() === UserRole::Driver && $driver->account_status === 'active'
            && DB::table('iomdms.delivery_staff as d')->join('iomdms.company_staff as s', 's.user_id', '=', 'd.user_id')
                ->join('iomdms.system_users as u', 'u.user_id', '=', 'd.user_id')
                ->where('d.user_id', $driver->getKey())->whereRaw(StaffOnboarding::completedStatusSql('s', 'u'))->exists(), 403);

        return DB::table('iomdms.route_assignments as a')
            ->join('iomdms.delivery_staff as d', 'd.user_id', '=', 'a.delivery_staff_id')
            ->join('iomdms.company_staff as staff', 'staff.user_id', '=', 'd.user_id')
            ->join('iomdms.system_users as account', 'account.user_id', '=', 'd.user_id')
            ->join('iomdms.routes as r', 'r.route_id', '=', 'a.route_id')
            ->join('iomdms.zones as z', 'z.zone_id', '=', 'r.zone_id')
            ->join('iomdms.vehicles as v', 'v.vehicle_id', '=', 'a.vehicle_id')
            ->where('a.delivery_staff_id', $driver->getKey())->whereRaw(StaffOnboarding::completedStatusSql())
            ->where('r.status', 'approved')->where('a.status', '<>', 'cancelled')
            ->where('account.role', UserRole::Driver->value)->where('account.account_status', 'active')
            ->whereNotNull('account.email_verified_at');
    }

    private function summary(Builder $scope): Builder
    {
        return $scope->select('a.assign_id', 'a.schedule_date', 'a.status', 'r.route_name', 'z.zone_name', 'v.number as vehicle_number')
            ->selectRaw('(select count(*) from iomdms.route_stops as counted where counted.route_id = a.route_id) as stop_count');
    }
}
