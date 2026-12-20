<?php

namespace App\Manufacturing;

use App\Models\Stock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use stdClass;

final class StockHistory
{
    public const CUSTODY = ['awaiting_dispatch', 'with_driver', 'with_worker', 'with_company', 'needs_review'];

    public const DIRECTIONS = ['company_to_driver', 'driver_to_worker', 'worker_to_driver', 'driver_to_company'];

    private const EVENT_FILTERS = ['direction', 'outcome', 'driver', 'from', 'to', 'assignment'];

    public function __construct(private readonly ProductionMonitoring $monitoring, private readonly WorkerItemCustody $custody) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function search(?string $zone, array $filters): array
    {
        $base = $this->monitoring->items()
            ->when($zone !== null, fn (Builder $query) => $query->where('w.zone_id', $zone));
        foreach (['week' => 'b.week_start_date', 'status' => 'i.status', 'stock' => 'i.stock_id'] as $key => $column) {
            if (isset($filters[$key])) {
                $base->where($column, $filters[$key]);
            }
        }
        foreach (['net' => 'i.unique_net_no', 'worker' => 'account.name', 'net_type' => 'type.type_name'] as $key => $column) {
            if (isset($filters[$key])) {
                $base->whereRaw("strpos(lower($column), lower(?)) > 0", [$filters[$key]]);
            }
        }

        match ($filters['discrepancy'] ?? null) {
            'open' => $base->where('issues.open_discrepancies', '>', 0),
            'resolved' => $base->where('issues.resolved_discrepancies', '>', 0),
            'none' => $base->where('issues.open_discrepancies', 0)->where('issues.resolved_discrepancies', 0),
            default => null,
        };

        if (array_intersect(self::EVENT_FILTERS, array_keys($filters)) !== []) {
            $base->whereExists(function (Builder $event) use ($filters): void {
                $event->selectRaw('1')->from('iomdms.stock_handover_items as line')
                    ->join('iomdms.stock_handovers as h', 'h.handover_id', '=', 'line.handover_id')
                    ->join('iomdms.route_assignments as a', 'a.assign_id', '=', 'h.route_assignment_id')
                    ->join('iomdms.system_users as driver', 'driver.user_id', '=', 'a.delivery_staff_id')
                    ->whereColumn('line.stock_item_id', 'i.item_id')->whereColumn('h.stock_id', 'b.stock_id');
                foreach (['direction' => 'h.type', 'outcome' => 'line.outcome', 'assignment' => 'h.route_assignment_id'] as $key => $column) {
                    if (isset($filters[$key])) {
                        $event->where($column, $filters[$key]);
                    }
                }
                if (isset($filters['driver'])) {
                    $event->whereRaw('strpos(lower(driver.name), lower(?)) > 0', [$filters['driver']]);
                }
                if (isset($filters['from'])) {
                    $event->where('h.handover_date', '>=', CarbonImmutable::parse($filters['from'], Stock::BUSINESS_TIMEZONE)->toIso8601String());
                }
                if (isset($filters['to'])) {
                    $event->where('h.handover_date', '<', CarbonImmutable::parse($filters['to'], Stock::BUSINESS_TIMEZONE)->addDay()->toIso8601String());
                }
            });
        }

        $size = ProductionMonitoring::PAGE_SIZE;
        if (! isset($filters['custody'])) {
            $page = $base->orderBy('i.item_id')->paginate($size);

            $rows = array_values(array_filter($page->items(), fn (mixed $row) => $row instanceof stdClass));

            return $page->setCollection(collect($this->present($rows)))->withQueryString()->toArray();
        }

        $number = (int) ($filters['page'] ?? 1);
        $offset = ($number - 1) * $size;
        $matches = [];
        $total = 0;
        $base->chunkById(200, function ($rows) use ($filters, $size, $offset, &$total, &$matches): void {
            foreach ($this->present(array_values($rows->all())) as $row) {
                if ($row['custody'] === $filters['custody'] && $total++ >= $offset && count($matches) < $size) {
                    $matches[] = $row;
                }
            }
        }, 'i.item_id', 'item_id');

        return (new LengthAwarePaginator($matches, $total, $size, $number, ['path' => LengthAwarePaginator::resolveCurrentPath()]))
            ->withQueryString()->toArray();
    }

    /**
     * @param  list<stdClass>  $items
     * @return list<array<string, mixed>>
     */
    private function present(array $items): array
    {
        $evidence = $this->custody->evidence($items);

        return array_map(function (stdClass $row) use ($evidence): array {
            $custody = $evidence[$row->item_id];
            $holder = match (true) {
                $custody['state'] === 'needs_review', $custody['hasUnscopedTransfer'] => 'needs_review',
                $custody['holderKind'] === 'company' => 'with_company',
                $custody['holderKind'] === 'driver' => 'with_driver',
                $custody['holderKind'] === 'worker' => 'with_worker',
                default => 'awaiting_dispatch',
            };

            return [
                'item_id' => $row->item_id, 'net' => $row->unique_net_no, 'worker' => $row->worker_name,
                'type' => $row->type_name, 'zone' => $row->zone_name, 'week' => $row->week_start_date, 'status' => $row->status,
                'custody' => $holder, 'open' => (int) $row->open_discrepancies, 'resolved' => (int) $row->resolved_discrepancies,
            ];
        }, $items);
    }
}
