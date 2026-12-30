<?php

namespace App\Accounts;

use App\Actions\StaffOnboarding;
use App\Models\User;
use App\UserRole;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

final class AccountDirectoryFilters
{
    public const STATUSES = ['active', 'deactivated', 'verified', 'not_verified'];

    /**
     * The caller supplies its authorized, searched and zone-scoped query before role/status filters.
     * Each facet excludes itself and respects the other facet. Only small aggregate groups are hydrated.
     *
     * @param  Builder<User>  $query
     * @param  array<string, mixed>  $filters
     * @param  list<string>  $roles
     * @return array{query: Builder<User>, counts: array{statuses: array<string, int>, roles: array<string, int>, all_roles: int}}
     */
    public function apply(Builder $query, array $filters, array $roles): array
    {
        [$sql, $bindings] = $this->verification($query, $roles);
        $candidates = (clone $query)->reorder()->select(['system_users.role', 'system_users.account_status'])
            ->selectRaw($sql.' AS directory_verified', $bindings);
        $groups = DB::query()->fromSub($candidates->toBase(), 'directory')
            ->select(['role', 'account_status', 'directory_verified'])->selectRaw('count(*) AS total')
            ->groupBy('role', 'account_status', 'directory_verified')->get();
        $role = (string) ($filters['role'] ?? '');
        $status = (string) ($filters['status'] ?? '');
        $counts = $this->counts($groups, $roles, $role, $status);
        $filtered = clone $query;
        if ($role !== '') {
            $filtered->where('system_users.role', $role);
        }
        if (in_array($status, ['active', 'deactivated'], true)) {
            $filtered->where('system_users.account_status', $status);
        } elseif (in_array($status, ['verified', 'not_verified'], true)) {
            $filtered->whereRaw(($status === 'not_verified' ? 'NOT ' : '').$sql, $bindings);
        }
        $filtered->selectRaw($sql.' AS is_verified', $bindings);

        return ['query' => $filtered, 'counts' => $counts];
    }

    /**
     * Same verification definition as StaffOnboarding::verifiedAccounts, using joined coordinates.
     * Private photo existence cannot be checked in SQL: stream only required photo identities.
     *
     * @param  Builder<User>  $query
     * @param  list<string>  $roles
     * @return array{literal-string, list<string>}
     */
    public function verification(Builder $query, array $roles): array
    {
        $photos = [];
        $photoRequired = StaffOnboarding::photoRequired();
        if ($photoRequired || in_array(UserRole::Admin->value, $roles, true)) {
            $photoQuery = (clone $query)->reorder()->select(['system_users.user_id', 'system_users.role', 'system_users.profile_pic'])->whereNotNull('system_users.profile_pic');
            if (! $photoRequired) {
                $photoQuery->where('system_users.role', UserRole::Admin->value);
            }
            foreach ($photoQuery->cursor() as $account) {
                if (StaffOnboarding::hasPhoto($account)) {
                    $photos[] = $account->getKey();
                }
            }
        }
        $photoSql = $photos === [] ? 'FALSE' : "system_users.user_id::text = ANY(string_to_array(?, ','))";
        if (! $photoRequired) {
            $photoSql = "(system_users.role <> 'admin' OR ".$photoSql.')';
        }
        $sql = "COALESCE((system_users.email_verified_at IS NOT NULL AND system_users.password_set_at IS NOT NULL
            AND system_users.role IN ('admin', 'manager', 'supervisor', 'delivery_staff', 'outside_worker')
            AND (system_users.role <> 'outside_worker' OR (worker_profile.latitude BETWEEN -90 AND 90 AND worker_profile.longitude BETWEEN -180 AND 180))
            AND ".$photoSql.'), FALSE)';

        return [$sql, $photos === [] ? [] : [implode(',', $photos)]];
    }

    /**
     * @param  Collection<int, stdClass>  $groups
     * @param  list<string>  $roles
     * @return array{statuses: array<string, int>, roles: array<string, int>, all_roles: int}
     */
    public function counts(Collection $groups, array $roles, string $selectedRole, string $selectedStatus): array
    {
        $statuses = array_fill_keys(['all', ...self::STATUSES], 0);
        $roleCounts = array_fill_keys($roles, 0);
        foreach ($groups as $group) {
            if (! array_key_exists($group->role, $roleCounts)) {
                continue;
            }
            $verified = in_array($group->directory_verified, [true, 1, '1', 't', 'true'], true);
            $total = (int) $group->total;
            if ($selectedRole === '' || $selectedRole === $group->role) {
                $statuses['all'] += $total;
                if (isset($statuses[$group->account_status])) {
                    $statuses[$group->account_status] += $total;
                }
                $statuses[$verified ? 'verified' : 'not_verified'] += $total;
            }
            $matches = match ($selectedStatus) {
                'active', 'deactivated' => $group->account_status === $selectedStatus,
                'verified' => $verified,
                'not_verified' => ! $verified,
                default => true,
            };
            if ($matches) {
                $roleCounts[$group->role] += $total;
            }
        }

        return ['statuses' => $statuses, 'roles' => $roleCounts, 'all_roles' => array_sum($roleCounts)];
    }
}
