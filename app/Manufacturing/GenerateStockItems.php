<?php

namespace App\Manufacturing;

use App\Models\NetType;
use App\Models\Stock;
use App\Models\User;
use App\NetTypeStatus;
use App\StockItemStatus;
use App\StockStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;

/** @internal Allocation route exposure is pending integration approval. */
final class GenerateStockItems
{
    public function __construct(
        private readonly WeeklyStockWorkforce $workforce,
        private readonly NetNumberGenerator $numbers,
        private readonly StockAllocationValidator $validator,
    ) {}

    /**
     * @param  array{outside_worker_id: string, week_start_date: string, planned_quantity: int}  $expected
     * @param  array<array-key, mixed>  $lines  Submitted line values to validate.
     * @param  array<array-key, mixed>  $expectedRates  Displayed decimal rates keyed by Net Type UUID.
     */
    public function generate(User $supervisor, string $stockId, array $expected, array $lines, array $expectedRates, ?Request $request = null): void
    {
        abort_unless($this->workforce->activeAllocationSupervisor($supervisor->user_id), 403);

        $quantities = $this->validator->quantities($lines);
        $rates = [];
        foreach ($expectedRates as $id => $value) {
            $rate = is_string($value) ? PieceRate::normalize($value) : null;
            if (! is_string($id) || ! Str::isUuid($id) || $rate === null || isset($rates[strtolower($id)])) {
                throw ValidationException::withMessages(['expected_rates' => 'Each selected Net Type requires its displayed rate.']);
            }
            $rates[strtolower($id)] = $rate;
        }
        if (array_diff_key($quantities, $rates) !== [] || array_diff_key($rates, $quantities) !== []) {
            throw ValidationException::withMessages(['expected_rates' => 'Each selected Net Type requires its displayed rate.']);
        }
        $total = array_sum($quantities);
        $today = CarbonImmutable::today(Stock::BUSINESS_TIMEZONE);

        try {
            DB::transaction(function (Connection $connection) use ($supervisor, $stockId, $expected, $quantities, $rates, $total, $today, $request): void {
                if ($connection->transactionLevel() === 1) {
                    $connection->statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
                } elseif ($connection->scalar('SHOW transaction_isolation') !== 'read committed') {
                    throw new LogicException('Weekly Stock allocation requires a Read Committed transaction.');
                }
                $stock = Stock::query()->whereKey($stockId)->lockForUpdate()->firstOrFail();
                $zoneId = $this->workforce->lockCurrentZoneId($supervisor->user_id, $today);
                abort_unless($zoneId !== null && $this->workforce->lockAllocationWorker($stock->outside_worker_id) === $zoneId, 404);
                abort_unless($this->workforce->activeAllocationSupervisor($supervisor->user_id, lock: true), 403);

                $week = CarbonImmutable::parse($stock->getRawOriginal('week_start_date'), Stock::BUSINESS_TIMEZONE);
                $plannedQuantity = (int) $stock->getRawOriginal('planned_quantity');
                if ($stock->outside_worker_id !== strtolower($expected['outside_worker_id']) || $week->toDateString() !== $expected['week_start_date'] ||
                    $plannedQuantity !== $expected['planned_quantity']) {
                    throw ValidationException::withMessages(['stale_stock' => 'The weekly Stock changed. Reload it before allocating items.']);
                }
                if ($stock->status === StockStatus::NetsAssigned && $stock->items()->exists()) {
                    throw ValidationException::withMessages(['already_allocated' => 'This Stock already contains items. Initial allocation requires no existing items.']);
                }
                if ($stock->status !== StockStatus::Planned) {
                    throw ValidationException::withMessages(['stock' => 'Only Planned Stocks with no existing items can receive an initial allocation.']);
                }
                if (! $this->workforce->lockAllocationWorkerEligibility($stock->outside_worker_id)) {
                    throw ValidationException::withMessages(['stock' => 'The outside worker is no longer eligible for allocation.']);
                }
                if ($stock->net_type_id !== null) {
                    abort_unless($request !== null && $request->user()?->getAuthIdentifier() === $supervisor->getKey(), 403);
                    app(DeliveryStockPlanning::class)->checkAssignment($request, $stock, $zoneId, $quantities);
                } elseif (! $this->workforce->canAllocateWeek($supervisor->user_id, $zoneId, $today, $week)) {
                    throw ValidationException::withMessages(['stock' => 'Allocation requires a current or future production week covered by your zone assignment without conflicts.']);
                }
                if ($stock->items()->exists()) {
                    throw ValidationException::withMessages(['already_allocated' => 'This Stock already contains items. Initial allocation requires no existing items.']);
                }
                if ($plannedQuantity > Stock::MAX_PLANNED_QUANTITY) {
                    throw ValidationException::withMessages(['oversized_stock' => 'Edit the planned quantity to at most '.number_format(Stock::MAX_PLANNED_QUANTITY).' items before allocating.']);
                }
                if ($plannedQuantity !== $total) {
                    throw ValidationException::withMessages(['lines' => 'Total item quantity must equal the planned Stock quantity.']);
                }

                $netTypes = NetType::query()->whereIn('net_type_id', array_keys($quantities))
                    ->orderBy('net_type_id')->sharedLock()->get()->keyBy('net_type_id');
                if ($netTypes->count() !== count($quantities) || $netTypes->contains(fn (NetType $type): bool => $type->status !== NetTypeStatus::Active)) {
                    throw ValidationException::withMessages(['lines' => 'All selected Net Types must exist and be Active.']);
                }
                if ($netTypes->contains(fn (NetType $type): bool => $type->unit_mfg_price !== $rates[$type->net_type_id])) {
                    throw ValidationException::withMessages([
                        'stale_rates' => 'One or more manufacturing rates have changed since you opened this allocation. Refresh and review the updated estimate before confirming.',
                    ]);
                }

                $this->validator->enforce($stock, $quantities);

                $numbers = $this->numbers->issue($total);
                $rows = [];
                foreach ($quantities as $netTypeId => $quantity) {
                    $rate = $netTypes->get($netTypeId)->unit_mfg_price;
                    for ($i = 0; $i < $quantity; $i++) {
                        $rows[] = [
                            'stock_id' => $stockId,
                            'net_type_id' => $netTypeId,
                            'unique_net_no' => $numbers[count($rows)],
                            'applied_unit_price' => $rate,
                            'status' => StockItemStatus::Planned->value,
                            'progress_percent' => 0,
                            'completed_at' => null,
                            'verified_at' => null,
                            'verified_by' => null,
                            'monthly_earning_id' => null,
                        ];
                    }
                }

                DB::table('iomdms.stock_items')->insert($rows);
                $stock->status = StockStatus::NetsAssigned;
                $stock->saveOrFail();
            }, 3);
        } catch (UniqueConstraintViolationException $exception) {
            if ($exception->index !== 'stock_items_unique_net_no_key') {
                throw $exception;
            }

            throw ValidationException::withMessages(['sequence' => 'The StockItem number sequence conflicts with an existing identifier. Contact an administrator.']);
        }
    }
}
