<?php

namespace App\Http\Controllers;

use App\Accounts\SupervisorStaffAccess;
use App\BusinessClock;
use App\Distribution\ReceiverVerification;
use App\Manufacturing\CapacityPercentage;
use App\Manufacturing\DeliveryStockPlanning;
use App\Manufacturing\WeeklyStockWorkforce;
use App\Models\User;
use App\UserRole;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
        $query = DB::table('iomdms.availability_requests as request')->join('iomdms.system_users as worker', 'worker.user_id', '=', 'request.outside_worker_id')->join('iomdms.outside_workers as profile', 'profile.user_id', '=', 'worker.user_id');
        if ($supervisor) {
            $query->whereIn('profile.zone_id', $this->access->currentAssignments($actor)->select('zone_id'));
        } else {
            $query->where('request.outside_worker_id', $actor->getKey());
        }

        return Inertia::render(($supervisor ? 'supervisor/' : 'worker/').'weekly-capacity-requests', ['supervisor' => $supervisor, 'notice' => $request->session()->get('capacity_notice'), 'period' => $this->weeks->upcoming(), 'requests' => $query->select('request.*', 'worker.name as worker_name')->orderByDesc('request.week_start_date')->orderBy('request.request_id')->paginate(12)->withQueryString()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $actor = $this->worker($request);
        $data = $request->validate(['week_start_date' => ['required', 'date_format:Y-m-d'], 'requested_capacity_percent' => ['required', 'numeric', 'decimal:0,2', 'between:0,100'], 'reason' => ['required', 'string', 'max:1000'], 'outside_worker_id' => ['missing'], 'status' => ['missing']]);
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
                $id = DB::scalar("INSERT INTO iomdms.availability_requests (outside_worker_id, week_start_date, requested_capacity_percent, reason, status) VALUES (?, ?, ?, ?, 'pending') RETURNING request_id", [$actor->getKey(), $data['week_start_date'], $percent, $data['reason']]);
                if (! is_string($id)) {
                    throw new \LogicException('PostgreSQL did not return the request UUID.');
                }
                $this->audit($actor, $id, 'capacity.requested', ['week_start_date' => $data['week_start_date'], 'requested_capacity_percent' => $percent, 'status' => 'pending']);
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
        $request->validate(['confirmed' => ['required', 'accepted']]);
        DB::transaction(function () use ($request, $capacityRequest, $decision): void {
            app(BusinessClock::class)->assertWritable();
            DB::select('SELECT pg_advisory_xact_lock(?)', [81219001]);
            $candidate = DB::table('iomdms.availability_requests')->where('request_id', $capacityRequest)->firstOrFail();
            $target = User::query()->whereKey($candidate->outside_worker_id)->firstOrFail();
            $this->access->target($request, $target);
            $currentActor = $this->access->actor($request);
            $zoneId = $this->workforce->lockCurrentZoneId($currentActor->getKey(), app(BusinessClock::class)->today());
            abort_unless($zoneId !== null && $this->workforce->lockAllocationWorker($target->getKey()) === $zoneId, 404);
            $actor = $this->access->actor($request, true);
            $this->access->target($request, $target);
            $row = DB::table('iomdms.availability_requests')->where('request_id', $capacityRequest)->lockForUpdate()->firstOrFail();
            if ($row->status !== 'pending') {
                throw ValidationException::withMessages(['request' => 'This request was already reviewed. Refresh the page.']);
            }
            if ($row->week_start_date !== $this->weeks->upcoming()['start']) {
                throw ValidationException::withMessages(['request' => 'Only upcoming-week requests can be reviewed.']);
            }
            DB::table('iomdms.availability_requests')->where('request_id', $capacityRequest)->update(['status' => $decision]);
            $this->audit($actor, $capacityRequest, 'capacity.'.$decision, ['status' => $decision, 'previous_status' => 'pending', 'requested_capacity_percent' => $row->requested_capacity_percent]);
        }, 3);

        return back()->with('capacity_notice', 'Weekly capacity request '.$decision.'.');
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
