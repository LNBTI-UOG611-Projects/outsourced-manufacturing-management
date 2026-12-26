<?php

namespace App\Manufacturing;

use App\BusinessClock;
use App\Distribution\ReceiverVerification;
use App\Http\Middleware\EnableWorkerManufacturingProgress;
use App\UserRole;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use stdClass;

final class WorkerMyNets
{
    public const FILTERS = ['all', 'not_started', 'in_progress', 'completed', 'partially_completed', 'verified', 'problem_reported', 'not_manufactured', 'cancelled'];

    /** @return array<string, mixed> */
    public function read(Request $request, bool $summaryOnly = false): array
    {
        $worker = app(ReceiverVerification::class)->actor($request);
        abort_unless($worker->supportedRole() === UserRole::Worker, 403);
        $input = $request->validate(['week' => ['nullable', 'date_format:Y-m-d'], 'status' => ['nullable', Rule::in(self::FILTERS)], 'search' => ['nullable', 'string', 'max:120'], 'page' => ['nullable', 'integer', 'between:1,1000000']]);
        $day = (int) DB::table('iomdms.outside_workers as worker')->join('iomdms.zones as z', 'z.zone_id', '=', 'worker.zone_id')->where('worker.user_id', $worker->getKey())->value('z.delivery_day');
        $upcoming = app(DeliveryStockPlanning::class)->upcoming($day, app(BusinessClock::class)->today());
        $current = CarbonImmutable::parse($upcoming['start'])->subWeek()->toDateString();
        $week = $input['week'] ?? $current;
        $filters = ['week' => $week, 'status' => $input['status'] ?? 'all', 'search' => trim($input['search'] ?? '')];
        $available = Schema::hasTable('iomdms.stock_item_sections');
        if (! $available) {
            return ['available' => false, 'enabled' => false, 'filters' => $filters, 'weeks' => [], 'summary' => null, 'nets' => null];
        }
        $stockQuery = DB::table('iomdms.stocks as s')->where('s.outside_worker_id', $worker->getKey())
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('iomdms.stock_handovers as h')->whereColumn('h.stock_id', 's.stock_id')
                ->where('h.type', 'driver_to_worker')->where('h.protocol_version', 1)->where('h.to_user_id', $worker->getKey())->where('h.receiver_confirmed_by', $worker->getKey())->whereIn('h.status', ['completed', 'partial']));
        $weekDates = (clone $stockQuery)->distinct()->pluck('s.week_start_date')->all();
        $weeks = collect(array_unique([$current, ...$weekDates]))->sortDesc()->map(fn (string $start): array => [
            'start' => $start, 'end' => CarbonImmutable::parse($start)->addWeek()->toDateString(), 'current' => $start === $current,
        ])->values()->all();
        $stocks = $stockQuery->whereDate('s.week_start_date', $week)->get(['s.stock_id', 's.planned_quantity', 's.status']);
        $items = DB::table('iomdms.stock_items as i')->join('iomdms.stocks as s', 's.stock_id', '=', 'i.stock_id')->join('iomdms.net_types as n', 'n.net_type_id', '=', 'i.net_type_id')
            ->whereIn('i.stock_id', $stocks->pluck('stock_id'))->where('s.outside_worker_id', $worker->getKey())
            ->orderBy('i.unique_net_no')->get(['i.*', 's.outside_worker_id', 's.status as parent_status', 'n.type_name']);
        $access = app(WorkerManufacturingAccess::class);
        $proof = $access->confirmations(array_values($items->map(fn (stdClass $item): string => $item->item_id)->all()), $worker->getKey());
        $custody = app(WorkerItemCustody::class)->evidence($items);
        $items = $items->filter(fn (stdClass $item): bool => $access->confirmedReceipt($custody[$item->item_id], $proof[$item->item_id] ?? []))->values();
        $held = $items->filter(fn (stdClass $item): bool => $access->received($custody[$item->item_id], $proof[$item->item_id] ?? [], $worker->getKey()))->pluck('item_id')->all();
        $defects = DB::table('iomdms.stock_item_discrepancies as d')->join('iomdms.system_users as reporter', 'reporter.user_id', '=', 'd.reported_by')
            ->whereIn('d.stock_item_id', $items->pluck('item_id'))->where('d.category', 'manufacturing_defect')->where('d.status', 'open')
            ->orderByDesc('d.reported_at')->get(['d.discrepancy_id', 'd.stock_item_id', 'd.description', 'd.reported_at', 'd.status', 'reporter.name as reporter_name', 'reporter.role as reporter_role'])->groupBy('stock_item_id');
        $unfinished = fn (stdClass $item): bool => in_array($item->status, ['planned', 'in_progress'], true);
        $summary = [
            'type_names' => $items->pluck('type_name')->unique()->values()->all(),
            'planned' => (int) $stocks->whereIn('stock_id', $items->pluck('stock_id'))->sum('planned_quantity'),
            'received' => $items->count(), 'in_progress' => $items->filter(fn (stdClass $item): bool => $item->status === 'in_progress' && (int) $item->progress_percent > 0 && ! $defects->has($item->item_id))->count(),
            'completed' => $items->where('status', 'completed')->count(), 'verified' => $items->where('status', 'verified')->count(),
            'blocked' => $items->filter(fn (stdClass $item): bool => ! in_array($item->status, ['cancelled', 'not_manufactured', 'verified'], true) && $defects->has($item->item_id))->count(),
            'average_progress' => $items->isEmpty() ? 0 : round((float) $items->avg('progress_percent'), 1),
            'awaiting_collection' => $items->filter(fn (stdClass $item): bool => $item->status === 'completed' && in_array($item->item_id, $held, true) && ! $defects->has($item->item_id))->count(),
        ];
        if ($summaryOnly) {
            return $summary;
        }
        $filtered = $items->filter(function (stdClass $item) use ($filters, $defects): bool {
            if ($filters['search'] !== '' && ! str_contains(mb_strtolower($item->unique_net_no), mb_strtolower($filters['search']))) {
                return false;
            }

            return match ($filters['status']) {
                'all' => true,
                'not_started' => in_array($item->status, ['planned', 'in_progress'], true) && (int) $item->progress_percent === 0 && ! $defects->has($item->item_id),
                'in_progress' => $item->status === 'in_progress' && (int) $item->progress_percent > 0 && ! $defects->has($item->item_id),
                'problem_reported' => $defects->has($item->item_id),
                default => $item->status === $filters['status'],
            };
        })->values();
        $page = (int) ($input['page'] ?? 1);
        $rows = $filtered->forPage($page, 20)->values();
        $sections = DB::table('iomdms.stock_item_sections')->whereIn('stock_item_id', $rows->pluck('item_id'))->get()->keyBy('stock_item_id');
        $enabled = EnableWorkerManufacturingProgress::enabled() && app(BusinessClock::class)->writeBlockReason() === null;
        $data = $rows->map(function (stdClass $item) use ($sections, $defects, $enabled, $unfinished, $held, $custody): array {
            $saved = $sections->get($item->item_id);
            $values = $saved === null ? null : collect(RecordWorkerProgress::SECTION_KEYS)->mapWithKeys(fn (string $key): array => [$key => (int) $saved->{$key.'_percent'}])->all();
            $legacy = $saved === null && (int) $item->progress_percent > 0;
            if ($values !== null) {
                try {
                    $legacy = RecordWorkerProgress::sectionOverall($values) !== (int) $item->progress_percent;
                } catch (ValidationException) {
                    $legacy = true;
                }
            }
            $canWork = $enabled && in_array($item->item_id, $held, true) && $unfinished($item) && $item->parent_status !== 'cancelled' && ! $defects->has($item->item_id);

            return ['item_id' => $item->item_id, 'net_number' => $item->unique_net_no, 'type_name' => $item->type_name, 'status' => $item->status,
                'progress_percent' => (int) $item->progress_percent, 'completed_at' => $item->completed_at,
                'sections' => $values, 'revision' => $saved === null ? 0 : (int) $saved->revision, 'legacy_breakdown' => $legacy,
                'can_update' => $canWork && ! $legacy, 'can_complete' => $canWork, 'can_report' => $canWork,
                'next_step' => $this->nextStep($item->status, $custody[$item->item_id], $defects->has($item->item_id)),
                'problems' => $defects->get($item->item_id, collect())->map(fn (stdClass $problem): array => ['id' => $problem->discrepancy_id, 'description' => $problem->description, 'reported_at' => $problem->reported_at, 'status' => $problem->status, 'reporter_name' => $problem->reporter_name, 'reporter_role' => $problem->reporter_role])->values()->all()];
        });
        $paginator = new LengthAwarePaginator($data, $filtered->count(), 20, $page, ['path' => $request->url()]);
        $paginator->appends($filters);

        return ['available' => true, 'enabled' => $enabled, 'filters' => $filters, 'weeks' => $weeks, 'summary' => $summary, 'nets' => $paginator];
    }

    /** @param array<string, mixed> $custody */
    private function nextStep(string $status, array $custody, bool $defect): string
    {
        if ($status === 'cancelled') {
            return 'Cancelled';
        }
        if ($defect) {
            return 'Awaiting Supervisor Inspection';
        }
        if ($status === 'not_manufactured') {
            return 'Not Manufactured — Awaiting Return/Disposition';
        }
        if ($status === 'verified') {
            return 'Manufacturing Verified';
        }
        if ($status === 'completed') {
            return match (true) {
                $custody['holderKind'] === 'worker' && $custody['worker_state'] === 'with_worker' => 'Awaiting Driver Collection',
                $custody['holderKind'] === 'driver' && $custody['state'] === 'with_driver' && ($custody['collectionConfirmed'] ?? false) => 'In Transit to Company',
                $custody['holderKind'] === 'company' && $custody['state'] === 'returned_to_company' && $custody['qualifiedReceipt'] && ($custody['collectionConfirmed'] ?? false) && ($custody['companyReceiptConfirmed'] ?? false) => 'Awaiting Supervisor Verification',
                default => 'Collection/Return Confirmation Requires Review',
            };
        }

        return $custody['holderKind'] === 'worker' ? 'Continue Manufacturing' : 'Manufacturing Unavailable — NET Not With Worker';
    }
}
