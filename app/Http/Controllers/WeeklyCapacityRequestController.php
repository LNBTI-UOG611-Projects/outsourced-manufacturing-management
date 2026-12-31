<?php

namespace App\Http\Controllers;

use App\Accounts\SupervisorStaffAccess;
use App\BusinessClock;
use App\Distribution\ReceiverVerification;
use App\Manufacturing\CapacityPercentage;
use App\Manufacturing\CapacityRequestTracking;
use App\Manufacturing\DeliveryStockPlanning;
use App\Manufacturing\WeeklyStockWorkforce;
use App\Models\User;
use App\UserRole;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class WeeklyCapacityRequestController extends Controller
{
    public function __construct(private readonly SupervisorStaffAccess $access, private readonly ReceiverVerification $sessions, private readonly WeeklyStockWorkforce $workforce, private readonly DeliveryStockPlanning $weeks) {}

    public function index(Request $request): Response
    {
        $supervisor = $request->user()?->supportedRole() === UserRole::Supervisor;
        $actor = $supervisor ? $this->access->actor($request) : $this->worker($request);
        $data = $request->validate(['search' => ['nullable', 'string', 'max:160'], 'status' => ['nullable', Rule::in(['all', 'pending', 'approved', 'rejected', 'cancelled'])],
            'week' => ['nullable', Rule::in(['all', 'previous', 'current', 'upcoming'])]]);
        $search = trim($data['search'] ?? '');
        $status = $data['status'] ?? 'all';
        $week = $supervisor ? ($data['week'] ?? 'all') : 'all';
        $period = $this->weeks->upcoming();
        $currentStart = CarbonImmutable::parse($period['start'])->subWeek()->toDateString();
        $zoneWarning = null;
        $query = DB::table('iomdms.availability_requests as request')
            ->join('iomdms.system_users as worker', 'worker.user_id', '=', 'request.outside_worker_id')
            ->join('iomdms.outside_workers as profile', 'profile.user_id', '=', 'worker.user_id')
            ->join('iomdms.company_staff as staff', 'staff.user_id', '=', 'worker.user_id')
            ->leftJoin('iomdms.system_users as reviewer', 'reviewer.user_id', '=', 'request.reviewed_by');
        if ($supervisor) {
            $assignment = $this->workforce->currentZone($actor->getKey(), app(BusinessClock::class)->today());
            $zone = $assignment['zoneId'];
            if ($zone === null) {
                $query->whereRaw('false');
                $zoneWarning = $assignment['conflict']
                    ? 'Your zone assignments conflict. Ask a Manager to resolve them before reviewing requests.'
                    : 'You have no current zone assignment. Ask a Manager to assign your zone to view its requests.';
            } else {
                $query->where('profile.zone_id', $zone);
            }
        } else {
            $query->where('request.outside_worker_id', $actor->getKey());
        }
        if ($week === 'previous') {
            $query->where('request.week_start_date', '<', $currentStart);
        } elseif ($week === 'current') {
            $query->whereDate('request.week_start_date', $currentStart);
        } elseif ($week === 'upcoming') {
            $query->whereDate('request.week_start_date', $period['start']);
        }
        if ($search !== '') {
            $needle = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%';
            $query->where(fn ($q) => $q->where('worker.name', 'ilike', $needle)->orWhere('staff.employee_code', 'ilike', $needle)->orWhere('request.reason', 'ilike', $needle));
        }
        $counts = ['all' => 0, 'pending' => 0, 'approved' => 0, 'rejected' => 0, 'cancelled' => 0];
        foreach ((clone $query)->select('request.status')->selectRaw('count(*) AS total')->groupBy('request.status')->get() as $row) {
            $counts[$row->status] = (int) $row->total;
            $counts['all'] += (int) $row->total;
        }
        if ($status !== 'all') {
            $query->where('request.status', $status);
        }

        return Inertia::render(($supervisor ? 'supervisor/' : 'worker/').'weekly-capacity-requests', [
            'supervisor' => $supervisor, 'notice' => $request->session()->get('capacity_notice'), 'period' => $period, 'zoneWarning' => $zoneWarning,
            'filters' => ['search' => $search, 'status' => $status, 'week' => $week], 'counts' => $counts,
            'requests' => $query->select('request.*', 'worker.name as worker_name', 'staff.employee_code', 'reviewer.name as reviewer_name')
                ->when(! $supervisor, fn ($query) => $query->orderByDesc('request.week_start_date'))
                ->orderByDesc('request.requested_at')->orderBy('request.request_id')->paginate(12)->withQueryString(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $actor = $this->worker($request);
        $data = $request->validate(['week_start_date' => ['required', 'date_format:Y-m-d'], 'requested_capacity_percent' => ['required', 'numeric', 'decimal:0,2', 'between:0,100'], 'reason' => ['required', 'string', 'max:1000'], 'outside_worker_id' => ['missing'], 'status' => ['missing'],
            'requested_at' => ['missing'], 'reviewed_by' => ['missing'], 'reviewed_at' => ['missing']]);
        try {
            DB::transaction(function () use ($request, $actor, $data): void {
                app(BusinessClock::class)->assertWritable();
                DB::select('SELECT pg_advisory_xact_lock(?)', [81219001]);
                $this->workforce->lockAllocationWorker($actor->getKey());
                $actor = $this->worker($request, true);
                if ($data['week_start_date'] !== $this->weeks->upcoming()['start']) {
                    throw ValidationException::withMessages(['week_start_date' => 'Select the upcoming Monday delivery week.']);
                }
                $exists = DB::table('iomdms.availability_requests')->where('outside_worker_id', $actor->getKey())->whereDate('week_start_date', $data['week_start_date'])->whereIn('status', ['pending', 'approved'])->exists();
                if ($exists) {
                    throw ValidationException::withMessages(['request' => 'A pending or approved request already exists for this week.']);
                }
                $percent = CapacityPercentage::basisPoints($data['requested_capacity_percent']) / 100;
                $tracking = CapacityRequestTracking::submission();
                $id = DB::scalar("INSERT INTO iomdms.availability_requests (outside_worker_id, week_start_date, requested_capacity_percent, reason, status, requested_at, reviewed_by, reviewed_at) VALUES (?, ?, ?, ?, 'pending', ?, NULL, NULL) RETURNING request_id", [$actor->getKey(), $data['week_start_date'], $percent, $data['reason'], $tracking['requested_at']]);
                if (! is_string($id)) {
                    throw new \LogicException('PostgreSQL did not return the request UUID.');
                }
                $this->audit($actor, $id, 'capacity.requested', ['week_start_date' => $data['week_start_date'], 'requested_capacity_percent' => $percent, 'status' => 'pending', ...$tracking]);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['request' => 'A pending or approved request already exists for this week.']);
        }

        return back()->with('capacity_notice', 'Weekly capacity request submitted.');
    }

    public function decide(Request $request, string $capacityRequest, string $decision): RedirectResponse
    {
        abort_unless($request->user()?->supportedRole() === UserRole::Supervisor, 403);
        $this->access->actor($request);
        abort_unless(in_array($decision, ['approved', 'rejected'], true), 404);
        $request->validate(['confirmed' => ['required', 'accepted'], 'requested_at' => ['missing'], 'reviewed_by' => ['missing'], 'reviewed_at' => ['missing']]);
        $this->reviewRequests($request, [$capacityRequest], $decision);

        return back()->with('capacity_notice', 'Weekly capacity request '.$decision.'.');
    }

    public function decideSelected(Request $request, string $decision): RedirectResponse
    {
        abort_unless($request->user()?->supportedRole() === UserRole::Supervisor, 403);
        $this->access->actor($request);
        abort_unless(in_array($decision, ['approved', 'rejected'], true), 404);
        $data = $request->validate(['confirmed' => ['required', 'accepted'], 'request_ids' => ['required', 'array', 'list', 'min:1', 'max:50'],
            'request_ids.*' => ['required', 'uuid', 'distinct'], 'requested_at' => ['missing'], 'reviewed_by' => ['missing'], 'reviewed_at' => ['missing']]);
        $this->reviewRequests($request, $data['request_ids'], $decision);

        return back()->with('capacity_notice', count($data['request_ids']).' capacity requests '.$decision.'.');
    }

    /** @param list<string> $requestIds */
    private function reviewRequests(Request $request, array $requestIds, string $decision): void
    {
        sort($requestIds, SORT_STRING);
        DB::transaction(function () use ($request, $requestIds, $decision): void {
            app(BusinessClock::class)->assertWritable();
            DB::select('SELECT pg_advisory_xact_lock(?)', [81219001]);
            foreach ($requestIds as $capacityRequest) {
                $candidate = DB::table('iomdms.availability_requests')->where('request_id', $capacityRequest)->firstOrFail();
                $target = User::query()->whereKey($candidate->outside_worker_id)->firstOrFail();
                $this->access->target($request, $target);
                $currentActor = $this->access->actor($request);
                $zoneId = $this->workforce->lockCurrentZoneId($currentActor->getKey(), app(BusinessClock::class)->today());
                abort_unless($zoneId !== null && $this->workforce->lockAllocationWorker($target->getKey()) === $zoneId, 404);
                $actor = $this->access->actor($request, true);
                $this->access->target($request, $target);
                $row = DB::table('iomdms.availability_requests')->where('request_id', $capacityRequest)->lockForUpdate()->firstOrFail();
                CapacityRequestTracking::requirePending($row->status);
                if ($row->week_start_date !== $this->weeks->upcoming()['start']) {
                    throw ValidationException::withMessages(['request' => 'Only upcoming-week requests can be reviewed.']);
                }
                $tracking = CapacityRequestTracking::review($actor);
                DB::table('iomdms.availability_requests')->where('request_id', $capacityRequest)->update(['status' => $decision, ...$tracking]);
                $this->audit($actor, $capacityRequest, 'capacity.'.$decision, ['status' => $decision, 'previous_status' => 'pending', 'requested_capacity_percent' => $row->requested_capacity_percent, ...$tracking]);
            }
        }, 3);
    }

    public function cancel(Request $request, string $capacityRequest): RedirectResponse
    {
        $actor = $this->worker($request);
        $request->validate(['confirmed' => ['required', 'accepted'], 'status' => ['missing'], 'outside_worker_id' => ['missing'],
            'reviewed_by' => ['missing'], 'reviewed_at' => ['missing'], 'requested_at' => ['missing']]);
        DB::transaction(function () use ($request, $actor, $capacityRequest): void {
            app(BusinessClock::class)->assertWritable();
            DB::select('SELECT pg_advisory_xact_lock(?)', [81219001]);
            $this->workforce->lockAllocationWorker($actor->getKey());
            $actor = $this->worker($request, true);
            $row = DB::table('iomdms.availability_requests')->where('request_id', $capacityRequest)
                ->where('outside_worker_id', $actor->getKey())->lockForUpdate()->firstOrFail();
            CapacityRequestTracking::requirePending($row->status);
            $updated = DB::table('iomdms.availability_requests')->where('request_id', $capacityRequest)
                ->where('outside_worker_id', $actor->getKey())->where('status', 'pending')->update(['status' => 'cancelled']);
            if ($updated !== 1) {
                throw ValidationException::withMessages(['request' => 'This request changed. Refresh the page.']);
            }
            $this->audit($actor, $capacityRequest, 'capacity.cancelled', ['status' => 'cancelled', 'previous_status' => 'pending',
                'requested_capacity_percent' => $row->requested_capacity_percent]);
        }, 3);

        return back()->with('capacity_notice', 'Capacity request cancelled.');
    }

    private function worker(Request $request, bool $lock = false): User
    {
        abort_unless($request->user()?->supportedRole() === UserRole::Worker, 403);
        $actor = $this->sessions->actor($request, $lock);
        abort_unless($actor->supportedRole() === UserRole::Worker, 403);

        return $actor;
    }

    /** @param array<string, mixed> $values */
    private function audit(User $actor, string $id, string $action, array $values): void
    {
        DB::table('iomdms.audit_logs')->insert(['actor_user_id' => $actor->getKey(), 'action' => $action, 'entity_type' => 'availability_requests', 'entity_id' => $id, 'new_values' => json_encode($values, JSON_THROW_ON_ERROR)]);
    }
}
