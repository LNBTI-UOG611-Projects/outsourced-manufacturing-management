<?php

namespace App\Manufacturing;

use App\Accounts\SupervisorStaffAccess;
use App\Models\NetType;
use App\Models\User;
use App\NetTypeStatus;
use App\UserRole;
use App\Zones\AssignmentPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use stdClass;

final class WorkerQualifications
{
    public function __construct(private readonly SupervisorStaffAccess $access, private readonly WeeklyStockWorkforce $workforce) {}

    /** @return array<string, mixed> */
    public function details(User $worker, bool $includeNetTypes = false): array
    {
        abort_unless($worker->supportedRole() === UserRole::Worker, 404);
        $skills = DB::table('iomdms.worker_qualifications as skill')->join('iomdms.net_types as net', 'net.net_type_id', '=', 'skill.net_type_id')
            ->where('skill.outside_worker_id', $worker->getKey())->orderBy('net.type_name')->orderBy('skill.qualification_id')
            ->get(['skill.qualification_id', 'skill.net_type_id', 'skill.weekly_capacity', 'skill.status', 'net.type_name', 'net.status as net_type_status']);

        return [
            'worker_id' => $worker->getKey(),
            'qualifications' => $skills->map(static fn ($skill): array => [
                'qualification_id' => $skill->qualification_id, 'net_type_id' => $skill->net_type_id,
                'type_name' => $skill->type_name, 'weekly_capacity' => (int) $skill->weekly_capacity, 'status' => $skill->status, 'net_type_status' => $skill->net_type_status,
            ])->values()->all(),
            'netTypes' => $includeNetTypes ? NetType::query()->where('status', NetTypeStatus::Active->value)->orderBy('type_name')->orderBy('net_type_id')->get(['net_type_id', 'type_name'])->all() : [],
        ];
    }

    public function add(Request $request, User $worker): void
    {
        try {
            DB::transaction(function () use ($request, $worker): void {
                [$actor, $target] = $this->lockedContext($request, $worker);
                $data = $request->validate([
                    'net_type_id' => ['required', 'uuid'],
                    'weekly_capacity' => ['required', 'numeric', 'integer', 'min:1', 'max:2147483647'],
                    'status' => ['missing'],
                ]);
                $net = NetType::query()->whereKey($data['net_type_id'])->sharedLock()->first();
                if ($net === null || $net->status !== NetTypeStatus::Active) {
                    throw ValidationException::withMessages(['net_type_id' => 'Select an existing active Net Type.']);
                }
                if (DB::table('iomdms.worker_qualifications')->where('outside_worker_id', $target->getKey())->where('net_type_id', $net->getKey())->exists()) {
                    throw ValidationException::withMessages(['net_type_id' => 'This Worker already has this qualification.']);
                }
                $new = ['outside_worker_id' => $target->getKey(), 'net_type_id' => $net->getKey(), 'weekly_capacity' => (int) $data['weekly_capacity'], 'status' => 'qualified'];
                $id = (string) Str::uuid();
                DB::table('iomdms.worker_qualifications')->insert(['qualification_id' => $id, ...$new]);
                $this->audit($actor, $id, null, $new);
            }, 3);
        } catch (UniqueConstraintViolationException $exception) {
            if ($exception->index !== 'uq_worker_qualifications_1') {
                throw $exception;
            }
            throw ValidationException::withMessages(['net_type_id' => 'This Worker already has this qualification.']);
        }
    }

    public function save(Request $request, User $worker): void
    {
        DB::transaction(function () use ($request, $worker): void {
            [$actor, $target] = $this->lockedContext($request, $worker);
            $data = $request->validate([
                'confirmed' => ['accepted'],
                'qualifications' => ['required', 'array', 'min:1'],
                'qualifications.*' => ['required', 'array:qualification_id,weekly_capacity,status,expected_weekly_capacity,expected_status'],
                'qualifications.*.qualification_id' => ['required', 'uuid', 'distinct'],
                'qualifications.*.weekly_capacity' => ['required', 'numeric', 'integer', 'min:1', 'max:2147483647'],
                'qualifications.*.status' => ['required', Rule::in(['qualified', 'disqualified'])],
                'qualifications.*.expected_weekly_capacity' => ['required', 'numeric', 'integer', 'min:0', 'max:2147483647'],
                'qualifications.*.expected_status' => ['required', Rule::in(['qualified', 'disqualified'])],
            ]);
            $query = DB::table('iomdms.worker_qualifications')->where('outside_worker_id', $target->getKey());
            NetType::query()->whereIn('net_type_id', (clone $query)->pluck('net_type_id'))->orderBy('net_type_id')->sharedLock()->get();
            $current = $query->orderBy('qualification_id')->lockForUpdate()->get()->keyBy('qualification_id');
            $ids = array_column($data['qualifications'], 'qualification_id');
            $existingIds = $current->keys()->all();
            sort($ids);
            sort($existingIds);
            if ($ids !== $existingIds) {
                throw ValidationException::withMessages(['qualifications' => 'Qualifications changed. Refresh the page and review all qualifications.']);
            }
            $changes = [];
            foreach ($data['qualifications'] as $index => $row) {
                $old = $current->get($row['qualification_id']);
                if ((int) $row['expected_weekly_capacity'] !== (int) $old->weekly_capacity || $row['expected_status'] !== $old->status) {
                    throw ValidationException::withMessages(['qualifications' => 'Qualifications changed. Refresh the page and try again.']);
                }
                $capacity = (int) $row['weekly_capacity'];
                if ($capacity < (int) $old->weekly_capacity && $this->allocatedWeeklyPeak($target->getKey(), $old->net_type_id) > $capacity) {
                    throw ValidationException::withMessages(["qualifications.$index.weekly_capacity" => 'Weekly capacity cannot be lower than the existing weekly allocation.']);
                }
                if ($capacity !== (int) $old->weekly_capacity || $row['status'] !== $old->status) {
                    $changes[] = [$old, ['outside_worker_id' => $target->getKey(), 'net_type_id' => $old->net_type_id, 'weekly_capacity' => $capacity, 'status' => $row['status']]];
                }
            }
            foreach ($changes as [$old, $new]) {
                DB::table('iomdms.worker_qualifications')->where('qualification_id', $old->qualification_id)
                    ->update(['weekly_capacity' => $new['weekly_capacity'], 'status' => $new['status']]);
                $this->audit($actor, $old->qualification_id, $old, $new);
            }
        }, 3);
    }

    /** @return array{User, User} */
    private function lockedContext(Request $request, User $worker): array
    {
        DB::select('SELECT pg_advisory_xact_lock(?)', [81219001]);
        $actor = $this->access->actor($request);
        $zone = $this->workforce->lockCurrentZoneId($actor->getKey(), CarbonImmutable::parse(AssignmentPeriod::today()));
        abort_unless($zone !== null && $this->access->currentAssignments($actor)->where('zone_id', $zone)->exists(), 403);
        abort_unless($this->workforce->lockAllocationWorker($worker->getKey()) === $zone, 404);
        $actor = $this->access->actor($request, lock: true);
        $target = User::query()->whereKey($worker->getKey())->sharedLock()->firstOrFail();
        DB::table('iomdms.company_staff')->where('user_id', $worker->getKey())->sharedLock()->first();
        abort_unless($target->supportedRole() === UserRole::Worker && $this->access->verified($target), 404);

        return [$actor, $target];
    }

    private function allocatedWeeklyPeak(string $worker, string $net): int
    {
        return (int) (DB::table('iomdms.stocks as stock')->join('iomdms.stock_items as item', 'item.stock_id', '=', 'stock.stock_id')
            ->where('stock.outside_worker_id', $worker)->where('stock.status', '<>', 'cancelled')->where('item.net_type_id', $net)
            ->groupBy('stock.week_start_date')->selectRaw('COUNT(*) AS quantity')->pluck('quantity')->max() ?? 0);
    }

    /** @param array{outside_worker_id: string, net_type_id: string, weekly_capacity: int, status: string} $new */
    private function audit(User $actor, string $id, ?stdClass $old, array $new): void
    {
        $previous = $old === null ? null : ['outside_worker_id' => $old->outside_worker_id, 'net_type_id' => $old->net_type_id, 'weekly_capacity' => (int) $old->weekly_capacity, 'status' => $old->status];
        DB::table('iomdms.audit_logs')->insert([
            'actor_user_id' => $actor->getKey(), 'entity_type' => 'worker_qualifications', 'entity_id' => $id,
            'action' => $old === null ? 'worker_qualification.created' : 'worker_qualification.updated',
            'old_values' => $previous === null ? null : json_encode($previous, JSON_THROW_ON_ERROR),
            'new_values' => json_encode($new, JSON_THROW_ON_ERROR),
        ]);
    }
}
