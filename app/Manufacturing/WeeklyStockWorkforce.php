<?php

namespace App\Manufacturing;

use App\Actions\StaffOnboarding;
use App\UserRole;
use App\Zones\AssignmentPeriod;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class WeeklyStockWorkforce
{
    public function hasSupervisorProfile(string $userId): bool
    {
        return DB::table('iomdms.supervisors')->where('user_id', $userId)->exists();
    }

    /** @return array{zoneId: ?string, conflict: bool} */
    public function currentZone(string $supervisorId, CarbonImmutable $actionDate): array
    {
        $active = $this->activeAssignmentsOverlapping($actionDate, $actionDate);
        $candidateZones = (clone $active)->where('supervisor_id', $supervisorId)->select('zone_id')->distinct();
        $otherSupervisor = $active->whereColumn('zone_id', 'candidate.zone_id')->where('supervisor_id', '<>', $supervisorId)
            ->selectRaw('1')->limit(1);
        $zones = DB::query()->fromSub($candidateZones, 'candidate')->select('zone_id')
            ->selectSub($otherSupervisor, 'has_other_supervisor')->limit(2)->get();
        $candidate = $zones->first();
        $conflict = $zones->count() > 1 || ($candidate !== null && $candidate->has_other_supervisor !== null);

        return ['zoneId' => $conflict ? null : $candidate?->zone_id, 'conflict' => $conflict];
    }

    public function lockCurrentZoneId(string $supervisorId, CarbonImmutable $actionDate): ?string
    {
        // Lock both endpoints against new foreign-key references and lock existing assignment rows against edits.
        if (DB::table('iomdms.supervisors')->where('user_id', $supervisorId)->lockForUpdate()->first(['user_id']) === null) {
            return null;
        }

        $zoneId = $this->currentZone($supervisorId, $actionDate)['zoneId'];
        if ($zoneId === null || DB::table('iomdms.zones')->where('zone_id', $zoneId)->lockForUpdate()->first(['zone_id']) === null) {
            return null;
        }

        DB::table('iomdms.supervisor_zone_assignments')->where('supervisor_id', $supervisorId)
            ->orWhere('zone_id', $zoneId)
            ->orderBy('assignment_id')->sharedLock()->get(['assignment_id']);

        return $this->currentZone($supervisorId, $actionDate)['zoneId'] === $zoneId ? $zoneId : null;
    }

    public function workersInZone(?string $zoneId): Builder
    {
        return $zoneId === null
            ? $this->workerRecords()->whereRaw('false')
            : $this->workerRecords()->where('worker.zone_id', $zoneId);
    }

    public function eligibleWorkersInZone(string $zoneId): Builder
    {
        return $this->eligibleWorkers($this->workersInZone($zoneId));
    }

    public function activeAllocationSupervisor(string $supervisorId, bool $lock = false): bool
    {
        $query = DB::table('iomdms.supervisors as supervisor')
            ->join('iomdms.company_staff as staff', 'staff.user_id', '=', 'supervisor.user_id')
            ->join('iomdms.system_users as account', 'account.user_id', '=', 'supervisor.user_id')
            ->where('supervisor.user_id', $supervisorId)
            ->where('account.role', UserRole::Supervisor->value)
            ->where('account.account_status', 'active')
            ->whereNotNull('account.email_verified_at')
            ->whereRaw(StaffOnboarding::completedStatusSql())->whereNotNull('account.password_set_at');

        if ($lock) {
            $query->lock('FOR SHARE OF staff, account');
        }

        return $query->first(['supervisor.user_id']) !== null;
    }

    public function lockAllocationWorker(string $workerId): ?string
    {
        return DB::table('iomdms.outside_workers')
            ->where('user_id', $workerId)
            ->lock('FOR NO KEY UPDATE')
            ->first(['zone_id'])?->zone_id;
    }

    public function lockAllocationWorkerEligibility(string $workerId): bool
    {
        return $this->eligibleWorkers($this->workerRecords()->where('worker.user_id', $workerId))
            ->lock('FOR SHARE OF staff, account')->first(['worker.user_id']) !== null;
    }

    public function activeVerifiedWorker(string $workerId, bool $lock = false): bool
    {
        $query = $this->eligibleWorkers($this->workerRecords()->where('worker.user_id', $workerId))
            ->whereNotNull('account.email_verified_at');
        if ($lock) {
            $query->lock('FOR SHARE OF staff, account');
        }

        return $query->first(['worker.user_id']) !== null;
    }

    private function workerRecords(): Builder
    {
        return DB::table('iomdms.outside_workers as worker')
            ->join('iomdms.company_staff as staff', 'staff.user_id', '=', 'worker.user_id')
            ->join('iomdms.system_users as account', 'account.user_id', '=', 'worker.user_id');
    }

    public function coversWeek(string $supervisorId, string $zoneId, CarbonImmutable $actionDate, CarbonImmutable $week): bool
    {
        $rows = DB::table('iomdms.supervisor_zone_assignments')->where('supervisor_id', $supervisorId)->where('zone_id', $zoneId)
            ->whereIn('status', ['active', 'scheduled', 'ended'])->get()->keyBy('assignment_id');
        $effective = $rows->filter(fn ($row): bool => in_array($row->status, ['active', 'scheduled'], true) && $row->effective_from <= $actionDate->toDateString() && $row->effective_to >= $actionDate->toDateString());
        if ($effective->count() !== 1) {
            return false;
        }
        $first = $last = $effective->first();
        $seen = [$first->assignment_id => true];
        while ($first->renewed_from_assignment_id !== null && ($parent = $rows->get($first->renewed_from_assignment_id)) !== null
            && ! isset($seen[$parent->assignment_id]) && CarbonImmutable::parse($parent->effective_to)->addDay()->toDateString() === $first->effective_from) {
            $seen[$parent->assignment_id] = true;
            $first = $parent;
        }
        while (true) {
            $children = $rows->where('renewed_from_assignment_id', $last->assignment_id);
            $child = $children->count() === 1 ? $children->first() : null;
            if ($child === null || isset($seen[$child->assignment_id]) || CarbonImmutable::parse($last->effective_to)->addDay()->toDateString() !== $child->effective_from) {
                break;
            }
            $seen[$child->assignment_id] = true;
            $last = $child;
        }

        return $first->effective_from <= $week->toDateString() && $last->effective_to >= $week->addDays(6)->toDateString();
    }

    public function hasWeekConflict(string $supervisorId, string $zoneId, CarbonImmutable $week): bool
    {
        // Call after verifying that the Supervisor's assignment covers the complete week.
        return $this->activeAssignmentsOverlapping($week, $week->addDays(6))
            ->where(function (Builder $query) use ($supervisorId, $zoneId): void {
                $query->where(fn (Builder $zone) => $zone->where('zone_id', $zoneId)->where('supervisor_id', '<>', $supervisorId))
                    ->orWhere(fn (Builder $supervisor) => $supervisor->where('supervisor_id', $supervisorId)->where('zone_id', '<>', $zoneId));
            })->exists();
    }

    public function canAllocateWeek(string $supervisorId, string $zoneId, CarbonImmutable $today, CarbonImmutable $week): bool
    {
        return $week->isMonday()
            && $week->greaterThanOrEqualTo($today->startOfWeek(CarbonInterface::MONDAY))
            && $this->coversWeek($supervisorId, $zoneId, $today, $week)
            && ! $this->hasWeekConflict($supervisorId, $zoneId, $week);
    }

    public function lockWorkerZone(string $workerId, bool $eligibleOnly = false): ?string
    {
        $query = $this->workerRecords()->where('worker.user_id', $workerId);

        if ($eligibleOnly) {
            $this->eligibleWorkers($query);
        }

        return $query->sharedLock()->first(['worker.zone_id'])?->zone_id;
    }

    private function eligibleWorkers(Builder $query): Builder
    {
        return $query->where('account.role', UserRole::Worker->value)
            ->whereNotNull('account.email_verified_at')
            ->where('account.account_status', 'active')
            ->whereRaw(StaffOnboarding::completedStatusSql())->whereNotNull('account.password_set_at');
    }

    private function activeAssignmentsOverlapping(CarbonImmutable $start, CarbonImmutable $end): Builder
    {
        return AssignmentPeriod::query($start->toDateString(), $end->toDateString());
    }
}
