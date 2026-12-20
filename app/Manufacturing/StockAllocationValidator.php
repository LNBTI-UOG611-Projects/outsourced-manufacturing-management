<?php

namespace App\Manufacturing;

use App\Models\Stock;
use App\StockStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * @phpstan-type Limits array{capacities: array<string, int>, usage: array<string, int>, used: int, weeklyMaximum: ?int, remainingOverall: ?int, blocked: array<string, string>}
 */
final class StockAllocationValidator
{
    /**
     * @param  array<array-key, mixed>  $lines
     * @return array<string, int>
     */
    public function quantities(array $lines): array
    {
        if (! array_is_list($lines) || $lines === [] || count($lines) > Stock::MAX_PLANNED_QUANTITY) {
            throw ValidationException::withMessages(['lines' => 'Add at least one Net Type within the Stock item limit.']);
        }

        $quantities = [];
        $total = 0;
        foreach ($lines as $index => $line) {
            if (! is_array($line) || array_diff(array_keys($line), ['net_type_id', 'quantity']) !== [] ||
                ! is_string($line['net_type_id'] ?? null) || ! Str::isUuid($line['net_type_id']) ||
                ! is_int($line['quantity'] ?? null) || $line['quantity'] < 1) {
                throw ValidationException::withMessages(["lines.$index" => 'Each line requires a valid Net Type and a positive whole quantity.']);
            }

            $id = strtolower($line['net_type_id']);
            if (isset($quantities[$id])) {
                throw ValidationException::withMessages(["lines.$index.net_type_id" => 'Select each Net Type only once.']);
            }
            if ($line['quantity'] > Stock::MAX_PLANNED_QUANTITY - $total) {
                throw ValidationException::withMessages(['lines' => 'A Stock can have at most '.number_format(Stock::MAX_PLANNED_QUANTITY).' items.']);
            }

            $quantities[$id] = $line['quantity'];
            $total += $line['quantity'];
        }

        return $quantities;
    }

    /** @param array<string, int> $quantities */
    public function enforce(Stock $stock, array $quantities): void
    {
        $limits = $this->limits($stock->outside_worker_id, $stock->getRawOriginal('week_start_date'), lock: true, excludeStockId: $stock->getKey());
        $errors = $this->errors($limits, $quantities);
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * For a write, call after locking the Outside Worker and selected catalog rows.
     *
     * @return Limits
     */
    public function limits(string $workerId, string $week, bool $lock = false, ?string $excludeStockId = null): array
    {
        $qualifications = DB::table('iomdms.worker_qualifications')->where('outside_worker_id', $workerId)->where('status', 'qualified')->orderBy('net_type_id');
        $requests = DB::table('iomdms.availability_requests')->where('outside_worker_id', $workerId)
            ->where('week_start_date', $week)->where('status', 'approved')->orderBy('request_id');
        if ($lock) {
            $qualifications->sharedLock();
            $requests->sharedLock();
        }

        $capacities = $qualifications->pluck('weekly_capacity', 'net_type_id')->map(fn ($value): int => (int) $value)->all();
        $approved = $requests->get(['request_type', 'requested_qty']);
        $blocked = match (true) {
            $approved->count() > 1 => ['availability' => 'Multiple approved availability decisions must be resolved before allocating.'],
            $approved->first()?->request_type === 'unavailable' => ['availability' => 'This worker is unavailable for the production week.'],
            default => [],
        };
        $weeklyMaximum = $approved->count() === 1 && $approved->first()->request_type === 'quantity_change'
            ? (int) $approved->first()->requested_qty
            : null;

        $commitments = DB::table('iomdms.stocks as stock')
            ->join('iomdms.stock_items as item', 'item.stock_id', '=', 'stock.stock_id')
            ->where('stock.outside_worker_id', $workerId)->where('stock.week_start_date', '<', CarbonImmutable::parse($week)->addWeek()->toDateString())->whereRaw('stock.week_start_date + 7 > ?::date', [$week])
            ->select('stock.stock_id', 'stock.status', 'stock.planned_quantity', 'item.net_type_id')
            ->selectRaw('COUNT(*) AS quantity')
            ->groupBy('stock.stock_id', 'stock.status', 'stock.planned_quantity', 'item.net_type_id')->get();
        $usage = [];
        foreach ($commitments->groupBy('stock_id') as $items) {
            $parent = $items->first();
            if ($parent->status === StockStatus::Cancelled->value || $items->sum('quantity') > $parent->planned_quantity) {
                $blocked['historical_commitments'] = 'Existing weekly StockItems need review before this worker can receive more items.';
            }
            if ($parent->status !== StockStatus::Cancelled->value) {
                foreach ($items as $item) {
                    $usage[$item->net_type_id] = ($usage[$item->net_type_id] ?? 0) + (int) $item->quantity;
                }
            }
        }

        $reserved = DB::table('iomdms.stocks as draft')->where('draft.outside_worker_id', $workerId)
            ->whereNotNull('draft.net_type_id')->where('draft.status', 'planned')
            ->where('draft.week_start_date', '<', CarbonImmutable::parse($week)->addWeek()->toDateString())
            ->whereRaw('draft.week_start_date + 7 > ?::date', [$week])
            ->when($excludeStockId !== null, fn ($query) => $query->where('draft.stock_id', '<>', $excludeStockId))
            ->whereNotExists(fn ($items) => $items->selectRaw('1')->from('iomdms.stock_items as allocated')->whereColumn('allocated.stock_id', 'draft.stock_id'))
            ->get(['draft.net_type_id', 'draft.planned_quantity']);
        foreach ($reserved as $draft) {
            $usage[$draft->net_type_id] = ($usage[$draft->net_type_id] ?? 0) + (int) $draft->planned_quantity;
        }

        $used = array_sum($usage);
        $remainingOverall = $weeklyMaximum === null ? null : max(0, $weeklyMaximum - $used);

        return compact('capacities', 'usage', 'used', 'weeklyMaximum', 'remainingOverall', 'blocked');
    }

    /**
     * @param  Limits  $limits
     * @param  array<string, int>  $quantities
     * @return array<string, string>
     */
    public function errors(array $limits, array $quantities): array
    {
        if ($limits['blocked'] !== []) {
            return $limits['blocked'];
        }

        $errors = [];
        foreach ($quantities as $netTypeId => $quantity) {
            if (! isset($limits['capacities'][$netTypeId])) {
                $errors["qualification.$netTypeId"] = 'This worker is not qualified for the selected Net Type.';
            } elseif ($quantity > $this->remaining($limits, $netTypeId)) {
                $errors["capacity.$netTypeId"] = 'The quantity exceeds the remaining capacity for this Net Type.';
            }
        }
        if ($limits['remainingOverall'] !== null && array_sum($quantities) > $limits['remainingOverall']) {
            $errors['availability'] = 'The total exceeds the approved remaining quantity for this production week.';
        }

        return $errors;
    }

    /** @param Limits $limits */
    public function remaining(array $limits, string $netTypeId): int
    {
        return max(0, ($limits['capacities'][$netTypeId] ?? 0) - ($limits['usage'][$netTypeId] ?? 0));
    }
}
