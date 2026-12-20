<?php

namespace App\Zones;

use App\Accounts\ManagerStaffAccess;
use App\Models\Stock;
use App\Models\User;
use App\UserRole;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use stdClass;

final class ManageZones
{
    public const DAYS = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];

    /** @param array<string, mixed> $data */
    public function zone(Request $request, array $data, ?string $id = null): string
    {
        return DB::transaction(function () use ($request, $data, $id): string {
            $actor = app(ManagerStaffAccess::class)->actor($request, lock: true);
            $current = $id === null ? null : $this->lockedZone($id);
            if ($current !== null) {
                $this->version($current, $data['expected_version']);
            }
            $name = preg_replace('/\s+/u', ' ', trim($data['zone_name']));
            if ($name === '' || DB::table('iomdms.zones')->whereRaw("lower(regexp_replace(btrim(zone_name), '\s+', ' ', 'g')) = lower(?)", [$name])
                ->when($id !== null, fn ($query) => $query->where('zone_id', '<>', $id))->exists()) {
                $this->invalid('zone_name', 'Use a unique, non-empty zone name.');
            }
            if ($current !== null && (int) $current->delivery_day !== (int) $data['delivery_day']) {
                $hasRoutes = DB::table('iomdms.routes')->where('zone_id', $id)->exists();
                $hasStock = DB::table('iomdms.stocks as stock')->join('iomdms.outside_workers as worker', 'worker.user_id', '=', 'stock.outside_worker_id')->where('worker.zone_id', $id)->exists();
                if ($hasRoutes || $hasStock) {
                    $this->invalid('delivery_day', 'This delivery day is referenced by routes or Stock records. Review those commitments before changing it.');
                }
            }
            $values = ['zone_name' => $name, 'delivery_day' => (int) $data['delivery_day']];
            if ($current !== null) {
                if ($current->zone_name === $name && (int) $current->delivery_day === $values['delivery_day']) {
                    return $id;
                }
                DB::table('iomdms.zones')->where('zone_id', $id)->update($values);
            } else {
                $id = DB::scalar('INSERT INTO iomdms.zones (zone_name, delivery_day) VALUES (?, ?) RETURNING zone_id', [$name, $values['delivery_day']]);
                if (! is_string($id)) {
                    throw new \LogicException('PostgreSQL did not return the generated zone UUID.');
                }
            }
            $this->audit($actor, 'zones', $id, $current === null ? 'zone.created' : 'zone.updated', $current === null ? null : ['zone_name' => $current->zone_name, 'delivery_day' => $current->delivery_day], $values);

            return $id;
        }, 3);
    }

    /** @param array<string, mixed> $data */
    public function assign(Request $request, string $zone, array $data): string
    {
        return $this->writeAssignment($request, $zone, $data);
    }

    /** @param array<string, mixed> $data */
    public function renew(Request $request, string $zone, string $id, array $data): string
    {
        return $this->writeAssignment($request, $zone, $data, $id);
    }

    /** @param array<string, mixed> $data */
    private function writeAssignment(Request $request, string $zone, array $data, ?string $parentId = null): string
    {
        return $this->constraintErrors(fn (): string => DB::transaction(function () use ($request, $zone, $data, $parentId): string {
            $actor = app(ManagerStaffAccess::class)->actor($request, lock: true);
            $parent = $parentId === null ? null : DB::table('iomdms.supervisor_zone_assignments')->where('assignment_id', $parentId)->where('zone_id', $zone)->first();
            abort_if($parentId !== null && $parent === null, 404);
            $supervisorId = $parent === null ? $data['supervisor_id'] : $parent->supervisor_id;
            DB::table('iomdms.supervisors')->where('user_id', $supervisorId)->lockForUpdate()->first();
            $this->lockedZone($zone);
            if ($parent !== null) {
                $parent = $this->lockedAssignment($zone, $parentId);
                $this->version($parent, $data['expected_version']);
                if (! AssignmentPeriod::effective($parent) || $parent->effective_to !== AssignmentPeriod::today()) {
                    $this->invalid('assignment', 'Renewal is available only on the final day of an effective assignment.');
                }
                if (DB::table('iomdms.supervisor_zone_assignments')->where('renewed_from_assignment_id', $parentId)->exists()) {
                    $this->invalid('assignment', 'This assignment has already been renewed.');
                }
            }
            $supervisor = User::query()->whereKey($supervisorId)->lockForUpdate()->first();
            if (! $supervisor instanceof User || $supervisor->supportedRole() !== UserRole::Supervisor || $supervisor->account_status !== 'active'
                || ! app(ManagerStaffAccess::class)->eligible($supervisor, lock: true)) {
                $this->invalid('supervisor_id', 'Select an active, fully verified Supervisor.');
            }
            $from = $parent === null ? ($data['effective_from'] ?? '') : CarbonImmutable::parse($parent->effective_to)->addDay()->toDateString();
            $to = $data['effective_to'] ?? null;
            Validator::make(['effective_from' => $from, 'effective_to' => $to], [
                'effective_from' => ['required', 'date_format:Y-m-d'], 'effective_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:effective_from'],
            ])->validate();
            if ($parent === null && $from !== AssignmentPeriod::today()) {
                $this->invalid('effective_from', 'A new assignment must start today. Future and backdated assignments are unavailable.');
            }
            $conflicts = DB::table('iomdms.supervisor_zone_assignments')
                ->whereRaw("occupancy_period && daterange(?::date, ?::date, '[]')", [$from, $to])
                ->where(fn ($endpoints) => $endpoints->where('zone_id', $zone)->orWhere('supervisor_id', $supervisorId))
                ->orderBy('assignment_id')->lockForUpdate()->get(['assignment_id']);
            if ($conflicts->isNotEmpty()) {
                $this->invalid('effective_from', 'The zone or Supervisor already has an overlapping assignment. Dates are inclusive.');
            }
            $description = $parent === null ? null : 'Assignment extended from '.CarbonImmutable::parse($parent->effective_to)->format('j F Y').' to '.CarbonImmutable::parse($to)->format('j F Y').'.';
            $values = ['manager_id' => $actor->getKey(), 'supervisor_id' => $supervisorId, 'zone_id' => $zone,
                'effective_from' => $from, 'effective_to' => $to, 'status' => $parent === null ? 'active' : 'scheduled', 'description' => $description, 'renewed_from_assignment_id' => $parentId];
            $id = DB::scalar('INSERT INTO iomdms.supervisor_zone_assignments (manager_id, supervisor_id, zone_id, effective_from, effective_to, status, description, renewed_from_assignment_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?) RETURNING assignment_id', array_values($values));
            if (! is_string($id)) {
                throw new \LogicException('PostgreSQL did not return the generated assignment UUID.');
            }
            $this->audit($actor, 'supervisor_zone_assignments', $id, $parent === null ? 'zone.supervisor_assigned' : 'zone.assignment_renewed', null, $values);

            return $id;
        }, 3));
    }

    /** @param array<string, mixed> $data */
    public function cancel(Request $request, string $zone, string $id, array $data): void
    {
        DB::transaction(function () use ($request, $zone, $id, $data): void {
            $actor = app(ManagerStaffAccess::class)->actor($request, lock: true);
            $candidate = DB::table('iomdms.supervisor_zone_assignments')->where('assignment_id', $id)->where('zone_id', $zone)->first();
            abort_if($candidate === null, 404);
            DB::table('iomdms.supervisors')->where('user_id', $candidate->supervisor_id)->lockForUpdate()->first();
            $this->lockedZone($zone);
            $assignment = $this->lockedAssignment($zone, $id);
            $this->version($assignment, $data['expected_version']);
            if (! AssignmentPeriod::effective($assignment)) {
                $this->invalid('assignment', 'Only a currently effective active assignment can be cancelled.');
            }
            $reason = trim($data['reason'] ?? '');
            if (mb_strlen($reason) < 10 || mb_strlen($reason) > 1000) {
                $this->invalid('reason', 'Provide a meaningful cancellation reason of 10 to 1,000 characters.');
            }
            $values = ['status' => 'cancelled', 'cancelled_at' => CarbonImmutable::now(Stock::BUSINESS_TIMEZONE), 'cancelled_by' => $actor->getKey(), 'cancellation_reason' => $reason];
            DB::table('iomdms.supervisor_zone_assignments')->where('assignment_id', $id)->update($values);
            $this->audit($actor, 'supervisor_zone_assignments', $id, 'zone.assignment_cancelled', ['status' => $assignment->status, 'effective_from' => $assignment->effective_from, 'effective_to' => $assignment->effective_to], $values);
        }, 3);
    }

    private function lockedAssignment(string $zone, string $id): stdClass
    {
        return DB::table('iomdms.supervisor_zone_assignments')->selectRaw('*, xmin::text as version')->where('assignment_id', $id)->where('zone_id', $zone)->lockForUpdate()->firstOrFail();
    }

    /** @param callable(): string $operation */
    private function constraintErrors(callable $operation): string
    {
        try {
            return $operation();
        } catch (QueryException $exception) {
            $message = $exception->getMessage();
            if ($exception->getCode() === '23P01' && (str_contains($message, 'ex_supervisor_zone_assignments_zone') || str_contains($message, 'ex_supervisor_zone_assignments_supervisor'))) {
                $this->invalid('effective_from', 'The zone or Supervisor already has an overlapping assignment. Refresh and review the dates.');
            }
            if ($exception->getCode() === '23505' && str_contains($message, 'uq_supervisor_zone_assignments_renewal')) {
                $this->invalid('assignment', 'This assignment has already been renewed.');
            }
            throw $exception;
        }
    }

    private function lockedZone(string $id): stdClass
    {
        return DB::table('iomdms.zones')->selectRaw('*, xmin::text as version')->where('zone_id', $id)->lockForUpdate()->firstOrFail();
    }

    private function version(stdClass $row, string $version): void
    {
        if ($row->version !== $version) {
            $this->invalid('expected_version', 'This record changed. Refresh its details and review again.');
        }
    }

    private function invalid(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>  $after
     */
    private function audit(User $actor, string $type, string $id, string $action, ?array $before, array $after): void
    {
        DB::table('iomdms.audit_logs')->insert(['actor_user_id' => $actor->getKey(), 'entity_type' => $type, 'entity_id' => $id, 'action' => $action,
            'old_values' => $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR), 'new_values' => json_encode($after, JSON_THROW_ON_ERROR)]);
    }
}
