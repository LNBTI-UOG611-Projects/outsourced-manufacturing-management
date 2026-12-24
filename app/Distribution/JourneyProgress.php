<?php

namespace App\Distribution;

use Illuminate\Support\Facades\DB;

final class JourneyProgress
{
    /** @param list<string> $assignments
     * @return array<string, array{completed: int, total: int, current_number: ?int, current_worker: ?string}>
     */
    public static function forAssignments(array $assignments): array
    {
        $result = [];
        if ($assignments === []) {
            return $result;
        }
        $stops = DB::table('iomdms.route_assignments as a')->join('iomdms.route_stops as stop', 'stop.route_id', '=', 'a.route_id')
            ->join('iomdms.system_users as worker', 'worker.user_id', '=', 'stop.outside_worker_id')
            ->leftJoin('iomdms.route_stop_visits as visit', fn ($join) => $join->on('visit.route_assignment_id', '=', 'a.assign_id')->on('visit.route_stop_id', '=', 'stop.stop_id'))
            ->whereIn('a.assign_id', $assignments)->orderBy('stop.stop_sequence')->orderBy('stop.stop_id')
            ->get(['a.assign_id', 'stop.stop_sequence', 'worker.name', 'visit.status']);
        foreach ($stops->groupBy('assign_id') as $id => $group) {
            $current = $group->first(fn ($stop) => in_array($stop->status, [null, 'pending', 'arrived'], true));
            $result[$id] = ['completed' => $group->where('status', 'completed')->count(), 'total' => $group->count(),
                'current_number' => $current?->stop_sequence, 'current_worker' => $current?->name];
        }

        return $result;
    }
}
