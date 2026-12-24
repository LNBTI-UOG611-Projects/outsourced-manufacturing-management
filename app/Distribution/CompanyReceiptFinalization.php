<?php

namespace App\Distribution;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class CompanyReceiptFinalization
{
    public static function verifiedLines(): Builder
    {
        return DB::table('iomdms.stock_handover_items as line')->join('iomdms.stock_handovers as h', 'h.handover_id', '=', 'line.handover_id')
            ->where('h.type', 'company_to_driver')->where('h.protocol_version', 1)->whereIn('h.status', ['completed', 'partial', 'failed'])
            ->whereNotNull('h.receiver_confirmed_at')->whereColumn('h.receiver_confirmed_by', 'h.to_user_id')
            ->where('line.verification_required', true)->whereNotNull('line.verified_at')->whereColumn('line.verified_by', 'h.to_user_id');
    }

    /** @param list<string> $items
     * @return list<string>
     */
    public static function shortages(array $items): array
    {
        return $items === [] ? [] : array_values(self::verifiedLines()->whereIn('line.stock_item_id', $items)
            ->where('line.outcome', 'not_transferred')->where('line.missing', true)->distinct()->pluck('line.stock_item_id')->map(static fn (string $id): string => $id)->all());
    }

    /** Query only already-authorized assignment IDs. Batch across all route cards.
     * @param  list<string>  $assignments
     * @return array<string, bool>
     */
    public static function outstandingRoutes(array $assignments): array
    {
        if ($assignments === []) {
            return [];
        }
        $stocks = DB::table('iomdms.route_assignments as a')->join('iomdms.routes as r', 'r.route_id', '=', 'a.route_id')
            ->join('iomdms.route_stops as stop', 'stop.route_id', '=', 'a.route_id')
            ->join('iomdms.outside_workers as worker', 'worker.user_id', '=', 'stop.outside_worker_id')
            ->join('iomdms.stocks as s', 's.outside_worker_id', '=', 'stop.outside_worker_id')
            ->whereIn('a.assign_id', $assignments)->whereColumn('worker.zone_id', 'r.zone_id')->whereColumn('s.week_start_date', 'a.schedule_date')
            ->whereIn('s.status', ['nets_assigned', 'in_progress', 'completed'])
            ->get(['a.assign_id', 'a.delivery_staff_id', 's.stock_id', 's.planned_quantity']);
        $items = DB::table('iomdms.stock_items')->whereIn('stock_id', $stocks->pluck('stock_id'))->get(['stock_id', 'item_id'])->groupBy('stock_id');
        $final = self::verifiedLines()->whereIn('h.route_assignment_id', $assignments)
            ->whereIn('h.stock_id', $stocks->pluck('stock_id'))->whereIn('line.outcome', ['transferred', 'not_transferred'])
            ->get(['h.route_assignment_id', 'h.to_user_id', 'line.stock_item_id', 'line.outcome', 'line.missing']);
        $accounted = [];
        foreach ($final as $line) {
            if ((bool) $line->missing === ($line->outcome === 'not_transferred')) {
                $accounted[$line->route_assignment_id][$line->to_user_id][$line->stock_item_id] = true;
            }
        }
        $pending = DB::table('iomdms.stock_handovers')->whereIn('route_assignment_id', $assignments)->where('type', 'company_to_driver')
            ->where('protocol_version', 1)->where('status', 'pending')->pluck('route_assignment_id')->all();
        $result = array_fill_keys($assignments, false);
        foreach ($stocks as $stock) {
            $ids = $items->get($stock->stock_id, collect())->pluck('item_id')->all();
            $result[$stock->assign_id] = $result[$stock->assign_id] || $ids === [] || count($ids) !== (int) $stock->planned_quantity
                || array_diff($ids, array_keys($accounted[$stock->assign_id][$stock->delivery_staff_id] ?? [])) !== [];
        }
        foreach ($pending as $assignment) {
            $result[$assignment] = true;
        }

        return $result;
    }
}
