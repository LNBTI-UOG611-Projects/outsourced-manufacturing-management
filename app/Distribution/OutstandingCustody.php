<?php

namespace App\Distribution;

use App\Manufacturing\WorkerItemCustody;
use Illuminate\Support\Facades\DB;

final class OutstandingCustody
{
    public function __construct(private readonly WorkerItemCustody $custody) {}

    /**
     * Include ambiguous records so journey closing can fail closed.
     * Call within the shared custody transaction when authorizing closure.
     *
     * @param  list<string>|null  $workerIds
     * @return array<string, array{count: int, week: string, examples: list<string>, categories: array<string, int>}>
     */
    public function forAssignment(string $assignment, ?array $workerIds = null): array
    {
        $outstanding = [];
        DB::table('iomdms.stock_items as i')->join('iomdms.stocks as s', 's.stock_id', '=', 'i.stock_id')
            ->when($workerIds !== null, fn ($query) => $query->whereIn('s.outside_worker_id', $workerIds))
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('iomdms.stock_handover_items as line')
                ->join('iomdms.stock_handovers as h', 'h.handover_id', '=', 'line.handover_id')
                ->whereColumn('line.stock_item_id', 'i.item_id')->where('h.route_assignment_id', $assignment)
                ->whereIn('h.type', ['company_to_driver', 'worker_to_driver'])->where('line.outcome', 'transferred'))
            ->select('i.item_id', 'i.unique_net_no', 'i.stock_id', 'i.completed_at', 's.outside_worker_id', 's.week_start_date')
            ->chunkById(100, function ($rows) use (&$outstanding, $assignment): void {
                $states = $this->custody->evidence($rows);
                foreach ($rows as $row) {
                    $state = $states[$row->item_id];
                    $category = match (true) {
                        $state['state'] === 'needs_review', $state['hasUnscopedTransfer'] => 'Needs review',
                        $state['holdingAssignment'] !== $assignment || $state['holderKind'] !== 'driver' => null,
                        in_array($state['collectionClass'], ['completed_manufacturing', 'legacy_completed'], true) => 'Collected completed',
                        $state['collectionClass'] === 'incomplete_manufacturing' => 'Collected incomplete',
                        $state['dispatchClass'] === 'incomplete_continuation' => 'Undelivered continuation',
                        default => 'Unused stock',
                    };
                    if ($category !== null) {
                        $entry = $outstanding[$row->stock_id] ?? ['count' => 0, 'week' => $row->week_start_date, 'examples' => [], 'categories' => []];
                        $entry['count']++;
                        $entry['categories'][$category] = ($entry['categories'][$category] ?? 0) + 1;
                        if (count($entry['examples']) < 4) {
                            $entry['examples'][] = $row->unique_net_no;
                        }
                        $outstanding[$row->stock_id] = $entry;
                    }
                }
            }, 'i.item_id', 'item_id');

        $unscoped = DB::table('iomdms.stock_handovers as h')->join('iomdms.stocks as s', 's.stock_id', '=', 'h.stock_id')
            ->where('h.route_assignment_id', $assignment)->whereIn('h.status', ['completed', 'partial'])
            ->when($workerIds !== null, fn ($query) => $query->whereIn('s.outside_worker_id', $workerIds))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('iomdms.stock_handover_items as line')->whereColumn('line.handover_id', 'h.handover_id'))
            ->groupBy('h.stock_id', 's.week_start_date')->get(['h.stock_id', 's.week_start_date']);
        foreach ($unscoped as $record) {
            $entry = $outstanding[$record->stock_id] ?? ['count' => 0, 'week' => $record->week_start_date, 'examples' => [], 'categories' => []];
            $entry['categories']['Unscoped transfer'] = 1;
            $outstanding[$record->stock_id] = $entry;
        }

        return $outstanding;
    }
}
