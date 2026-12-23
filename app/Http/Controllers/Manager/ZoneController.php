<?php

namespace App\Http\Controllers\Manager;

use App\Accounts\ManagerStaffAccess;
use App\Actions\StaffOnboarding;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Zones\AssignmentPeriod;
use App\Zones\ManageZones;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use stdClass;

final class ZoneController extends Controller
{
    public function __construct(private readonly ManagerStaffAccess $access, private readonly ManageZones $zones) {}

    public function index(Request $request): Response
    {
        $this->access->actor($request);
        if (! Schema::hasColumn('iomdms.supervisor_zone_assignments', 'occupancy_period')) {
            return Inertia::render('manager/zones', ['migrationRequired' => true, 'zones' => ['data' => [], 'total' => 0, 'current_page' => 1, 'last_page' => 1, 'prev_page_url' => null, 'next_page_url' => null],
                'supervisors' => [], 'days' => ManageZones::DAYS, 'today' => AssignmentPeriod::today(), 'filters' => ['search' => '', 'delivery_day' => '', 'assignment' => ''], 'createdZone' => null]);
        }
        $filters = $request->validate(['search' => ['nullable', 'string', 'max:160'], 'delivery_day' => ['nullable', 'integer', 'between:1,7'], 'assignment' => ['nullable', Rule::in(['assigned', 'unassigned'])]]);
        $current = AssignmentPeriod::query(AssignmentPeriod::today(), AssignmentPeriod::today());
        $query = DB::table('iomdms.zones')->selectRaw('zones.*, zones.xmin::text as version');
        if (filled($filters['search'] ?? null)) {
            $query->where('zone_name', 'ilike', '%'.addcslashes(trim($filters['search']), '\\%_').'%');
        }
        if (filled($filters['delivery_day'] ?? null)) {
            $query->where('delivery_day', $filters['delivery_day']);
        }
        if (($filters['assignment'] ?? '') === 'assigned') {
            $query->whereIn('zone_id', (clone $current)->select('zone_id'));
        } elseif (($filters['assignment'] ?? '') === 'unassigned') {
            $query->whereNotIn('zone_id', (clone $current)->select('zone_id'));
        }
        $zones = $query->orderBy('zone_name')->orderBy('zone_id')->paginate(12)->withQueryString();
        $assignments = (clone $current)->join('iomdms.system_users as person', 'person.user_id', '=', 'supervisor_id')
            ->whereIn('zone_id', $zones->getCollection()->pluck('zone_id'))->selectRaw('supervisor_zone_assignments.*, supervisor_zone_assignments.xmin::text as version, person.name as supervisor_name')
            ->selectRaw('EXISTS (SELECT 1 FROM iomdms.supervisor_zone_assignments renewal WHERE renewal.renewed_from_assignment_id = supervisor_zone_assignments.assignment_id) AS has_renewal')->get()->groupBy('zone_id');
        $latestAssignments = DB::table('iomdms.supervisor_zone_assignments')->whereIn('zone_id', $zones->getCollection()->pluck('zone_id'))
            ->selectRaw('DISTINCT ON (zone_id) *')->orderBy('zone_id')->orderByDesc('effective_from')->orderByDesc('assigned_at')->get()->keyBy('zone_id');
        $zones->through(function (stdClass $zone) use ($assignments, $latestAssignments): array {
            $rows = $assignments->get($zone->zone_id, collect());
            $latest = $latestAssignments->get($zone->zone_id);

            return [...(array) $zone, 'current_supervisors' => $rows->pluck('supervisor_name')->all(),
                'current_assignment' => $rows->count() === 1 ? $this->assignment($rows->first()) : null,
                'last_assignment' => $latest,
                'assignment_state' => $rows->isNotEmpty() ? 'active' : ($latest === null || $latest->effective_from > AssignmentPeriod::today() ? 'unassigned' : AssignmentPeriod::status($latest))];
        });
        $candidateQuery = User::query()->where('role', 'supervisor')->where('account_status', 'active')->whereNotNull('email_verified_at')->whereNotNull('password_set_at')->when(StaffOnboarding::photoRequired(), fn ($query) => $query->whereNotNull('profile_pic'))
            ->whereNotExists(fn ($assignments) => $assignments->selectRaw('1')->from('iomdms.supervisor_zone_assignments as assignment')
                ->whereColumn('assignment.supervisor_id', 'system_users.user_id')
                ->whereRaw("assignment.occupancy_period && daterange(?::date, NULL, '[)')", [AssignmentPeriod::today()]))
            ->orderBy('name');
        $candidates = $this->access->eligibleAccounts($candidateQuery)->map(fn (User $user): array => ['user_id' => $user->getKey(), 'name' => $user->name, 'email' => $user->email])->values();
        $created = $request->session()->get('created_zone_id');

        return Inertia::render('manager/zones', ['zones' => $zones, 'supervisors' => $candidates, 'days' => ManageZones::DAYS, 'today' => AssignmentPeriod::today(),
            'filters' => ['search' => $filters['search'] ?? '', 'delivery_day' => $filters['delivery_day'] ?? '', 'assignment' => $filters['assignment'] ?? ''],
            'notice' => $request->session()->get('zone_notice'), 'createdZone' => is_string($created) ? DB::table('iomdms.zones')->where('zone_id', $created)->first(['zone_id', 'zone_name']) : null]);
    }

    public function show(Request $request, string $zoneId): JsonResponse
    {
        $this->access->actor($request);
        $this->requireMigration();
        $zone = DB::table('iomdms.zones')->selectRaw('*, xmin::text as version')->where('zone_id', $zoneId)->firstOrFail();
        $history = DB::table('iomdms.supervisor_zone_assignments as assignment')->join('iomdms.system_users as person', 'person.user_id', '=', 'assignment.supervisor_id')
            ->join('iomdms.system_users as manager', 'manager.user_id', '=', 'assignment.manager_id')
            ->leftJoin('iomdms.system_users as canceller', 'canceller.user_id', '=', 'assignment.cancelled_by')
            ->where('zone_id', $zoneId)->selectRaw('assignment.*, assignment.xmin::text as version, person.name as supervisor_name, manager.name as manager_name, canceller.name as cancelled_by_name')
            ->selectRaw('EXISTS (SELECT 1 FROM iomdms.supervisor_zone_assignments renewal WHERE renewal.renewed_from_assignment_id = assignment.assignment_id) AS has_renewal')
            ->orderByDesc('assigned_at')->orderByDesc('effective_from')->orderBy('assignment_id')->get()
            ->map(fn (stdClass $row): array => $this->assignment($row));

        return response()->json(['zone' => $zone, 'assignments' => $history])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->zoneData($request, false);
        $id = $this->zones->zone($request, $data);

        return to_route('manager.zones.index')->with(['zone_notice' => 'Zone created. Assign a Supervisor now or later.', 'created_zone_id' => $id]);
    }

    public function update(Request $request, string $zoneId): RedirectResponse
    {
        $this->zones->zone($request, $this->zoneData($request, true), $zoneId);

        return to_route('manager.zones.index')->with('zone_notice', 'Zone updated.');
    }

    public function assign(Request $request, string $zoneId): RedirectResponse
    {
        $data = $this->validateFields($request, ['supervisor_id' => ['required', 'uuid'], 'effective_from' => ['required', 'date_format:Y-m-d'],
            'effective_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:effective_from'], 'confirmed' => ['required', 'accepted']]);
        $this->zones->assign($request, $zoneId, $data);

        return back()->with('zone_notice', 'Supervisor assignment saved.');
    }

    public function renew(Request $request, string $zoneId, string $assignmentId): RedirectResponse
    {
        $data = $this->validateFields($request, ['expected_version' => ['required', 'string', 'regex:/^[0-9]+$/D'], 'confirmed' => ['required', 'accepted'], 'effective_to' => ['required', 'date_format:Y-m-d']]);
        $this->zones->renew($request, $zoneId, $assignmentId, $data);

        return back()->with('zone_notice', 'Assignment renewed. The original dates and history are preserved.');
    }

    public function cancel(Request $request, string $zoneId, string $assignmentId): RedirectResponse
    {
        $data = $this->validateFields($request, ['expected_version' => ['required', 'string', 'regex:/^[0-9]+$/D'], 'confirmed' => ['required', 'accepted'], 'reason' => ['required', 'string', 'min:10', 'max:1000']]);
        if (mb_strlen(trim($data['reason'])) < 10) {
            throw ValidationException::withMessages(['reason' => 'Provide a meaningful reason of at least 10 characters.']);
        }
        $this->zones->cancel($request, $zoneId, $assignmentId, $data);

        return back()->with('zone_notice', 'Assignment cancelled. History preserved and responsibility released.');
    }

    /** @return array<string, mixed> */
    private function assignment(stdClass $row): array
    {
        $renewed = (bool) $row->has_renewal;
        unset($row->has_renewal);

        return [...(array) $row, 'status' => AssignmentPeriod::status($row), 'effective' => AssignmentPeriod::effective($row),
            'can_renew' => ! $renewed && AssignmentPeriod::effective($row) && $row->effective_to === AssignmentPeriod::today(),
            'renewed' => $renewed];
    }

    /** @return array<string, mixed> */
    private function zoneData(Request $request, bool $edit): array
    {
        return $this->validateFields($request, ['zone_name' => ['required', 'string', 'max:160'], 'delivery_day' => ['required', 'integer', 'between:1,7'],
            ...($edit ? ['expected_version' => ['required', 'string', 'regex:/^[0-9]+$/D']] : [])]);
    }

    /**
     * @param  array<string, list<mixed>>  $rules
     * @return array<string, mixed>
     */
    private function validateFields(Request $request, array $rules): array
    {
        $this->access->actor($request);
        $this->requireMigration();
        $extra = array_diff_key($request->except('_token', '_method'), $rules);
        if ($extra !== []) {
            throw ValidationException::withMessages(array_fill_keys(array_keys($extra), 'This field is not accepted for this action.'));
        }

        return $request->validate($rules);
    }

    private function requireMigration(): void
    {
        abort_unless(Schema::hasColumn('iomdms.supervisor_zone_assignments', 'occupancy_period'), 503, 'The reviewed Supervisor assignment lifecycle migration is required before Zone Management changes.');
    }
}
