<?php

namespace App\Manufacturing;

use App\Actions\StaffOnboarding;
use App\Models\Stock;
use App\UserRole;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use LogicException;
use stdClass;

final class ProductionMonitoring
{
    public const PAGE_SIZE = 20;

    public const CUSTODY_STATES = ['awaiting_delivery', 'with_worker', 'with_driver', 'returned_to_company', 'needs_review'];

    public function __construct(
        private readonly WeeklyStockWorkforce $workforce,
        private readonly WorkerItemCustody $custody,
        private readonly ManufacturingVerification $verification,
    ) {}

    public function hasDiscrepancySchema(): bool
    {
        return DB::scalar("SELECT to_regclass('iomdms.stock_item_discrepancies') IS NOT NULL") === true;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T
     */
    public function snapshot(Closure $read): mixed
    {
        return DB::transaction(function (Connection $db) use ($read) {
            if ($db->transactionLevel() === 1) {
                $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            } elseif (! in_array($db->scalar('SHOW transaction_isolation'), ['repeatable read', 'serializable'], true)) {
                throw new LogicException('Production monitoring requires a consistent snapshot.');
            }

            return $read();
        });
    }

    /** @return array{zoneId: ?string, conflict: bool, access: bool} */
    public function scope(string $actor, UserRole $role): array
    {
        if ($role === UserRole::Supervisor) {
            if (! $this->workforce->activeAllocationSupervisor($actor)) {
                return ['zoneId' => null, 'conflict' => false, 'access' => false];
            }

            return $this->workforce->currentZone($actor, CarbonImmutable::today(Stock::BUSINESS_TIMEZONE)) + ['access' => true];
        }

        $access = DB::table('iomdms.managers as manager')
            ->join('iomdms.company_staff as staff', 'staff.user_id', '=', 'manager.user_id')
            ->join('iomdms.system_users as account', 'account.user_id', '=', 'manager.user_id')
            ->where('manager.user_id', $actor)->where('account.role', UserRole::Manager->value)
            ->where('account.account_status', 'active')->whereNotNull('account.email_verified_at')
            ->whereRaw(StaffOnboarding::completedStatusSql())->whereNotNull('account.password_set_at')->exists();

        return ['zoneId' => null, 'conflict' => false, 'access' => $access];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function dashboard(string $week, ?string $zoneId, bool $manager, array $filters): array
    {
        $overview = new ProductionMetrics;
        $workers = $zones = $results = [];
        $itemPage = (int) ($filters['page'] ?? 1);
        $workerPage = (int) ($filters['worker_page'] ?? 1);
        $zonePage = (int) ($filters['zone_page'] ?? 1);
        $total = 0;

        $batches = $this->batches()->whereBetween('b.week_start_date', [$week, CarbonImmutable::parse($week)->addDays(6)->toDateString()]);
        if (! $manager) {
            $batches->where('w.zone_id', $zoneId);
        }
        $recordMetrics = function (stdClass $row, Closure $record) use (&$workers, &$zones, $overview, $zoneId, $manager): void {
            if ($manager) {
                $zones[$row->zone_id] ??= ['id' => $row->zone_id, 'name' => $row->zone_name, 'metrics' => new ProductionMetrics];
                $record($zones[$row->zone_id]['metrics']);
            }
            if ($zoneId === null || $row->zone_id === $zoneId) {
                $workers[$row->outside_worker_id] ??= [
                    'id' => $row->outside_worker_id, 'name' => $row->worker_name, 'zone' => $row->zone_name, 'stock_id' => $row->stock_id, 'metrics' => new ProductionMetrics,
                ];
                $record($workers[$row->outside_worker_id]['metrics']);
                $record($overview);
            }
        };
        $batches->select('b.stock_id', 'b.outside_worker_id', 'b.planned_quantity', 'b.status', 'w.zone_id', 'z.zone_name', 'account.name as worker_name')
            ->selectRaw('counts.item_count, (counts.item_count = b.planned_quantity AND CASE WHEN b.status IN (?, ?) THEN counts.started = 0 WHEN b.status = ? THEN counts.started > 0 AND counts.manufactured < counts.item_count ELSE counts.manufactured = counts.item_count END) AS batch_consistent', ['planned', 'nets_assigned', 'in_progress'])
            ->joinLateral(DB::table('iomdms.stock_items as i')->whereColumn('i.stock_id', 'b.stock_id')->selectRaw(
                "count(*) AS item_count, count(*) FILTER (WHERE status <> 'planned') AS started, count(*) FILTER (WHERE status IN ('completed', 'verified')) AS manufactured"
            ), 'counts')
            ->chunkById(250, function ($rows) use ($recordMetrics): void {
                foreach ($rows as $row) {
                    $recordMetrics($row, fn (ProductionMetrics $metrics) => $metrics->addBatch($row));
                }
            }, 'b.stock_id', 'stock_id');

        $items = $this->items()->whereBetween('b.week_start_date', [$week, CarbonImmutable::parse($week)->addDays(6)->toDateString()]);
        if (! $manager) {
            $items->where('w.zone_id', $zoneId);
        }
        $items->chunkById(250, function ($rows) use ($recordMetrics, $zoneId, $filters, $itemPage, &$results, &$total): void {
            $custody = $this->custody->evidence($rows);
            foreach ($rows as $row) {
                $state = $custody[$row->item_id]['state'];
                $readyForVerification = $this->verification->verificationBlock((array) $row, $custody[$row->item_id], $row->open_discrepancies > 0, CarbonImmutable::now()) === null;
                $recordMetrics($row, fn (ProductionMetrics $metrics) => $metrics->addItem($row, $state, $readyForVerification));

                if (($zoneId !== null && $row->zone_id !== $zoneId) || ! $this->matches($row, $state, $filters)) {
                    continue;
                }
                $total++;
                if ($total > ($itemPage - 1) * self::PAGE_SIZE && count($results) < self::PAGE_SIZE) {
                    $results[] = array_diff_key((array) $row, array_flip(['verified_at', 'verified_by', 'monthly_earning_id', 'applied_unit_price']))
                        + ['custody' => $state];
                }
            }
        }, 'i.item_id', 'item_id');

        return [
            'summary' => $overview->summary(), 'results' => $results, 'total' => $total,
            'workers' => $this->summaries($workers, $workerPage), 'workerTotal' => count($workers),
            'zones' => $this->summaries($zones, $zonePage), 'zoneTotal' => count($zones),
            'zoneOptions' => $manager ? DB::table('iomdms.zones')->orderBy('zone_name')->orderBy('zone_id')->get(['zone_id', 'zone_name']) : [],
        ];
    }

    /** @return array<string, mixed> */
    public function detail(string $itemId, ?string $zoneId): array
    {
        $row = $this->items()->where('i.item_id', $itemId)->when($zoneId !== null, fn (Builder $query) => $query->where('w.zone_id', $zoneId))->firstOrFail();
        $evidence = $this->custody->evidence([$row])[$itemId];
        $reason = $this->verification->verificationBlock((array) $row, $evidence, $row->open_discrepancies > 0, CarbonImmutable::now());
        if ($reason === null && ! $this->verification->parentAllowsVerification($row->stock_id, (int) $row->planned_quantity, $row->stock_status)) {
            $reason = 'The parent Stock needs review before verification.';
        }
        $history = DB::table('iomdms.stock_item_discrepancies as d')
            ->join('iomdms.system_users as reporter', 'reporter.user_id', '=', 'd.reported_by')
            ->leftJoin('iomdms.system_users as resolver', 'resolver.user_id', '=', 'd.resolved_by')
            ->where('d.stock_item_id', $itemId)->orderByDesc('d.reported_at')->orderBy('d.discrepancy_id')
            ->paginate(self::PAGE_SIZE, ['d.*', 'reporter.name as reporter_name', 'resolver.name as resolver_name'], 'history_page')->withQueryString();

        return [
            'item' => array_diff_key((array) $row, array_flip(['monthly_earning_id'])),
            'custody' => $evidence, 'blockReason' => $reason, 'discrepancies' => $history,
            'transfers' => $this->custody->timeline($row, $evidence['dispatchedAt']),
            'verifier' => $row->verified_by === null ? null : DB::table('iomdms.system_users')->where('user_id', $row->verified_by)->value('name'),
        ];
    }

    private function batches(): Builder
    {
        return DB::table('iomdms.stocks as b')->join('iomdms.outside_workers as w', 'w.user_id', '=', 'b.outside_worker_id')
            ->join('iomdms.system_users as account', 'account.user_id', '=', 'w.user_id')
            ->join('iomdms.zones as z', 'z.zone_id', '=', 'w.zone_id')->where('b.status', '<>', 'cancelled');
    }

    public function items(): Builder
    {
        $discrepancies = DB::table('iomdms.stock_item_discrepancies as d')->whereColumn('d.stock_item_id', 'i.item_id')
            ->selectRaw("count(*) FILTER (WHERE status = 'open') AS open_discrepancies, count(*) FILTER (WHERE status = 'resolved') AS resolved_discrepancies");

        return $this->batches()->join('iomdms.stock_items as i', 'i.stock_id', '=', 'b.stock_id')
            ->join('iomdms.net_types as type', 'type.net_type_id', '=', 'i.net_type_id')
            ->joinLateral($discrepancies, 'issues')
            ->select('i.item_id', 'i.unique_net_no', 'i.status', 'i.progress_percent', 'i.completed_at', 'i.verified_at',
                'i.verified_by', 'i.monthly_earning_id', 'i.applied_unit_price', 'type.type_name', 'b.stock_id', 'b.outside_worker_id',
                'b.week_start_date', 'b.status as stock_status', 'b.planned_quantity', 'w.zone_id', 'z.zone_name',
                'account.name as worker_name', 'issues.open_discrepancies', 'issues.resolved_discrepancies');
    }

    /** @param array<string, mixed> $filters */
    private function matches(stdClass $row, string $custody, array $filters): bool
    {
        foreach (['search' => 'unique_net_no', 'worker' => 'worker_name', 'net_type' => 'type_name'] as $filter => $column) {
            if (isset($filters[$filter]) && mb_stripos($row->{$column}, $filters[$filter]) === false) {
                return false;
            }
        }
        if ((isset($filters['status']) && $row->status !== $filters['status'])
            || (isset($filters['custody']) && $custody !== $filters['custody'])
            || (isset($filters['item_zone']) && $row->zone_id !== $filters['item_zone'])) {
            return false;
        }

        return match ($filters['discrepancy'] ?? null) {
            'open' => $row->open_discrepancies > 0,
            'resolved' => $row->resolved_discrepancies > 0,
            'none' => $row->open_discrepancies + $row->resolved_discrepancies === 0,
            default => true,
        };
    }

    /**
     * @param  array<string, array<string, mixed>>  $records
     * @return list<array<string, mixed>>
     */
    private function summaries(array $records, int $page): array
    {
        usort($records, fn (array $a, array $b) => strnatcasecmp($a['name'], $b['name']) ?: strcmp($a['id'], $b['id']));

        return array_map(function (array $record): array {
            $record['metrics'] = $record['metrics']->summary();

            return $record;
        }, array_slice($records, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE));
    }
}
