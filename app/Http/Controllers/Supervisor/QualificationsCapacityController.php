<?php

namespace App\Http\Controllers\Supervisor;

use App\Accounts\SupervisorStaffAccess;
use App\Actions\StaffOnboarding;
use App\Http\Controllers\Controller;
use App\Manufacturing\WorkerQualifications;
use App\Models\NetType;
use App\Models\User;
use App\NetTypeStatus;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class QualificationsCapacityController extends Controller
{
    public function __construct(private readonly SupervisorStaffAccess $access, private readonly WorkerQualifications $qualifications) {}

    public function index(Request $request): Response
    {
        $actor = $this->access->actor($request);
        $filters = $request->validate(['search' => ['nullable', 'string', 'max:160'], 'zone_id' => ['prohibited']]);
        $query = $this->access->query($actor)->where('system_users.role', 'outside_worker');
        if (filled($filters['search'] ?? null)) {
            $search = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim($filters['search'])).'%';
            $query->where('system_users.name', 'ilike', $search);
        }
        $ids = (clone $query)->get()->filter(fn (User $worker): bool => $this->access->verified($worker))->modelKeys();
        $workers = $query->whereIn('system_users.user_id', $ids)->orderBy('system_users.name')->orderBy('system_users.user_id')
            ->paginate(12)->withQueryString();
        $skills = DB::table('iomdms.worker_qualifications as skill')->join('iomdms.net_types as net', 'net.net_type_id', '=', 'skill.net_type_id')
            ->whereIn('skill.outside_worker_id', $workers->getCollection()->modelKeys())->orderBy('net.type_name')->orderBy('skill.qualification_id')
            ->get(['skill.qualification_id', 'skill.outside_worker_id', 'skill.net_type_id', 'skill.weekly_capacity', 'skill.status', 'net.type_name', 'net.status as net_type_status'])->groupBy('outside_worker_id');
        $workers->through(fn (User $worker): array => [
            'user_id' => $worker->getKey(), 'name' => $worker->name, 'employee_code' => $worker->getAttribute('employee_code'),
            'profile_pic' => StaffOnboarding::hasPhoto($worker) ? route('supervisor.zone-staff.photo', $worker->getKey(), absolute: false).'?v='.hash('sha256', (string) $worker->profile_pic) : null,
            'qualifications' => ($skills->get($worker->getKey()) ?? collect())->map(static fn ($skill): array => [
                'qualification_id' => $skill->qualification_id, 'net_type_id' => $skill->net_type_id,
                'type_name' => $skill->type_name, 'weekly_capacity' => (int) $skill->weekly_capacity, 'status' => $skill->status, 'net_type_status' => $skill->net_type_status,
            ])->values()->all(),
        ]);

        return Inertia::render('supervisor/qualifications-capacity', [
            'workers' => $workers,
            'netTypes' => NetType::query()->where('status', NetTypeStatus::Active->value)->orderBy('type_name')->orderBy('net_type_id')->get(['net_type_id', 'type_name']),
            'filters' => ['search' => $filters['search'] ?? ''],
            'hasZone' => $this->access->currentAssignments($actor)->exists(),
        ]);
    }

    public function store(Request $request, User $worker): RedirectResponse
    {
        $this->qualifications->add($request, $worker);

        return $this->success('Qualification added.');
    }

    public function update(Request $request, User $worker): RedirectResponse
    {
        $this->qualifications->save($request, $worker);

        return $this->success('Qualification updated.');
    }

    private function success(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }
}
