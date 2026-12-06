<?php

namespace App\Manufacturing;

use App\UserRole;
use Carbon\CarbonImmutable;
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

    private function workerRecords(): Builder
    {
        return DB::table('iomdms.outside_workers as worker')
            ->join('iomdms.company_staff as staff', 'staff.user_id', '=', 'worker.user_id')
            ->join('iomdms.system_users as account', 'account.user_id', '=', 'worker.user_id');
    }

    public function coversWeek(string $supervisorId, string $zoneId, CarbonImmutable $actionDate, CarbonImmutable $week): bool
    {
        return $this->activeAssignmentsOverlapping($actionDate, $actionDate)
            ->where('supervisor_id', $supervisorId)
            ->where('zone_id', $zoneId)
            ->where('effective_from', '<=', $week->toDateString())
            ->where(function (Builder $query) use ($week): void {
                $query->whereNull('effective_to')->orWhere('effective_to', '>=', $week->addDays(6)->toDateString());
            })
            ->exists();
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

    public function lockWorkerZone(string $workerId, bool $eligibleOnly = false): ?string
    {
        $query = $this->workerRecords()->where('worker.user_id', $workerId);

        if ($eligibleOnly) {
            $query->where('account.role', UserRole::Worker->value)
                ->where('account.account_status', 'active')
                ->where('staff.status', 'active');
        }

        return $query->sharedLock()->first(['worker.zone_id'])?->zone_id;
    }

    private function activeAssignmentsOverlapping(CarbonImmutable $start, CarbonImmutable $end): Builder
    {
        return DB::table('iomdms.supervisor_zone_assignments')
            ->where('status', 'active')
            ->where('effective_from', '<=', $end->toDateString())
            ->where(function (Builder $query) use ($start): void {
                $query->whereNull('effective_to')->orWhere('effective_to', '>=', $start->toDateString());
            });
    }
}
