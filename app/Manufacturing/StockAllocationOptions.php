<?php

namespace App\Manufacturing;

use App\Models\NetType;
use App\Models\Stock;
use App\Models\User;
use App\NetTypeStatus;
use App\StockStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use stdClass;

/** @phpstan-import-type Limits from StockAllocationValidator */
final class StockAllocationOptions
{
    private const SUGGESTION_LIMIT = 10;

    public function __construct(
        private readonly WeeklyStockWorkforce $workforce,
        private readonly StockAllocationValidator $validator,
    ) {}

    /** @return array<string, mixed> */
    public function forStock(User $supervisor, string $stockId): array
    {
        $stock = $this->context($supervisor, $stockId);
        ['types' => $types, 'limits' => $limits, 'blocked' => $capacityBlocks] = $this->capacity($stock->outside_worker_id, $stock->week_start_date, $stock->planned_quantity, $stock->stock_id);
        $blocked = $this->stockBlocks($stock) + $capacityBlocks;
        unset($stock->worker_eligible, $stock->week_eligible, $stock->zone_id);

        return [
            'stock' => $stock,
            'eligibility' => ['eligible' => $blocked === [], 'blocked' => $blocked],
            'netTypes' => $types,
            'adviceNetTypes' => NetType::query()->where('status', NetTypeStatus::Active->value)
                ->orderBy('type_name')->orderBy('net_type_id')->get(['net_type_id', 'type_name'])->all(),
            'availability' => [
                'weeklyMaximum' => $limits['weeklyMaximum'],
                'remainingOverall' => $limits['remainingOverall'],
                'used' => $limits['used'],
                'restriction' => $limits['blocked']['availability'] ?? null,
            ],
            'maxPlannedQuantity' => Stock::MAX_PLANNED_QUANTITY,
        ];
    }

    public function hasCapacity(string $workerId, string $week, int $quantity): bool
    {
        return $this->capacity($workerId, $week, $quantity)['blocked'] === [];
    }

    /** @return array{types: list<array{net_type_id: string, type_name: string, unit_mfg_price: string, weekly_capacity: int, used: int, remaining: int}>, limits: Limits, blocked: array<string, string>} */
    private function capacity(string $workerId, string $week, int $quantity, ?string $exclude = null): array
    {
        $limits = $this->validator->limits($workerId, $week, excludeStockId: $exclude);
        $types = NetType::query()->whereIn('net_type_id', array_keys($limits['capacities']))
            ->where('status', NetTypeStatus::Active->value)->orderBy('type_name')->orderBy('net_type_id')->get()
            ->map(fn (NetType $type): array => [
                'net_type_id' => $type->net_type_id,
                'type_name' => $type->type_name,
                'unit_mfg_price' => $type->unit_mfg_price,
                'weekly_capacity' => $limits['capacities'][$type->net_type_id],
                'used' => $limits['usage'][$type->net_type_id] ?? 0,
                'remaining' => $this->validator->remaining($limits, $type->net_type_id),
            ]);
        $blocked = $limits['blocked'];
        if ($blocked === []) {
            if ($limits['remainingOverall'] !== null && $limits['remainingOverall'] < $quantity) {
                $blocked['availability'] = 'The planned quantity exceeds the approved remaining weekly quantity.';
            }
            if ($types->sum('remaining') < $quantity) {
                $blocked['capacity'] = 'The Active qualified Net Types have insufficient remaining capacity for this Stock.';
            }
        }

        return ['types' => array_values($types->all()), 'limits' => $limits, 'blocked' => $blocked];
    }

    /**
     * @param  array<array-key, mixed>  $lines
     * @return array<string, mixed>
     */
    public function alternatives(User $supervisor, string $stockId, array $lines, bool $singleType): array
    {
        $stock = $this->context($supervisor, $stockId);
        $blocks = $this->stockBlocks($stock);
        // An ineligible original worker is itself a reason to look for an alternative.
        unset($blocks['worker']);
        if ($blocks !== []) {
            throw ValidationException::withMessages($blocks);
        }

        $quantities = $this->validator->quantities($lines);
        $total = array_sum($quantities);
        if ($singleType ? count($quantities) !== 1 || $total > $stock->planned_quantity : $total !== $stock->planned_quantity) {
            throw ValidationException::withMessages(['lines' => 'Use one line within the planned quantity for single-type advice, or match the planned total for a full allocation.']);
        }
        if (NetType::query()->whereKey(array_keys($quantities))->where('status', NetTypeStatus::Active->value)->count() !== count($quantities)) {
            throw ValidationException::withMessages(['lines' => 'All selected Net Types must exist and be Active.']);
        }

        $candidates = $this->workforce->eligibleWorkersInZone($stock->zone_id)
            ->where('worker.user_id', '<>', $stock->outside_worker_id)
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('iomdms.worker_qualifications as skill')
                ->whereColumn('skill.outside_worker_id', 'worker.user_id')->where('skill.status', 'qualified')
                ->whereIn('skill.net_type_id', array_keys($quantities))
                ->groupBy('skill.outside_worker_id')->havingRaw('COUNT(*) = ?', [count($quantities)]))
            ->select('worker.user_id as worker_id', 'account.name')
            ->lazyById(50, 'worker.user_id', 'worker_id');

        $workers = [];
        foreach ($candidates as $candidate) {
            $limits = $this->validator->limits($candidate->worker_id, $stock->week_start_date);
            if ($limits['used'] !== 0 || $this->validator->errors($limits, $quantities) !== []) {
                continue;
            }
            $existing = DB::table('iomdms.stocks')->where('outside_worker_id', $candidate->worker_id)
                ->where('week_start_date', $stock->week_start_date)->where('status', '<>', StockStatus::Cancelled->value)
                ->first(['stock_id', 'status', 'planned_quantity']);
            if ($existing !== null && $existing->status !== StockStatus::Planned->value) {
                continue;
            }
            $workers[] = [
                'outside_worker_id' => $candidate->worker_id,
                'worker_name' => $candidate->name,
                'stock_id' => $existing?->stock_id,
                'remaining_by_type' => array_map(
                    fn (string $netTypeId): int => $this->validator->remaining($limits, $netTypeId),
                    array_combine(array_keys($quantities), array_keys($quantities)),
                ),
                'remaining_overall' => $limits['remainingOverall'],
                'workflow' => match (true) {
                    $existing === null => 'create_stock',
                    $singleType => 'review_existing',
                    (int) $existing->planned_quantity !== $total => 'edit_existing',
                    default => 'use_existing',
                },
            ];
            if (count($workers) === self::SUGGESTION_LIMIT) {
                break;
            }
        }

        return [
            'scope' => $singleType ? 'single_type' : 'full_allocation',
            'week_start_date' => $stock->week_start_date,
            'quantities' => $quantities,
            'workers' => $workers,
        ];
    }

    private function context(User $supervisor, string $stockId): stdClass
    {
        abort_unless($this->workforce->activeAllocationSupervisor($supervisor->user_id), 403);
        $today = CarbonImmutable::today(Stock::BUSINESS_TIMEZONE);
        $zoneId = $this->workforce->currentZone($supervisor->user_id, $today)['zoneId'];
        abort_if($zoneId === null, 404);

        $stock = $this->workforce->workersInZone($zoneId)
            ->join('iomdms.stocks as stock', 'stock.outside_worker_id', '=', 'worker.user_id')
            ->join('iomdms.zones as zone', 'zone.zone_id', '=', 'worker.zone_id')
            ->where('stock.stock_id', $stockId)
            ->select('stock.stock_id', 'stock.outside_worker_id', 'account.name as worker_name', 'zone.zone_name',
                'worker.zone_id', 'stock.week_start_date', 'stock.planned_quantity', 'stock.status')
            ->selectSub(DB::table('iomdms.stock_items as item')->whereColumn('item.stock_id', 'stock.stock_id')->selectRaw('COUNT(*)'), 'item_count')
            ->first();
        abort_if($stock === null, 404);

        $stock->worker_eligible = $this->workforce->eligibleWorkersInZone($zoneId)
            ->where('worker.user_id', $stock->outside_worker_id)->exists();
        $stock->week_eligible = $this->workforce->canAllocateWeek(
            $supervisor->user_id, $zoneId, $today, CarbonImmutable::parse($stock->week_start_date, Stock::BUSINESS_TIMEZONE),
        );
        $stock->planned_quantity = (int) $stock->planned_quantity;
        $stock->item_count = (int) $stock->item_count;

        return $stock;
    }

    /** @return array<string, string> */
    private function stockBlocks(stdClass $stock): array
    {
        return match (true) {
            $stock->status !== StockStatus::Planned->value => ['stock' => 'Only a Planned Stock can receive an initial allocation.'],
            $stock->item_count > 0 => ['already_allocated' => 'This Stock already contains items.'],
            ! $stock->week_eligible => ['week' => 'Allocation requires a current or future production week covered by your zone assignment without conflicts.'],
            $stock->planned_quantity > Stock::MAX_PLANNED_QUANTITY => ['oversized_stock' => 'Edit the planned quantity within the Stock item limit before allocating.'],
            ! $stock->worker_eligible => ['worker' => 'The outside worker is no longer eligible for allocation.'],
            default => [],
        };
    }
}
