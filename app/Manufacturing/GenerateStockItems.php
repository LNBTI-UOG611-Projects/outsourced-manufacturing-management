<?php

namespace App\Manufacturing;

use App\Models\NetType;
use App\Models\Stock;
use App\Models\User;
use App\NetTypeStatus;
use App\StockItemStatus;
use App\StockStatus;
use App\UserRole;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** @internal SCRUM-31 must supply real allocation validation before exposing a write entry point. */
final class GenerateStockItems
{
    public function __construct(
        private readonly WeeklyStockWorkforce $workforce,
        private readonly NetNumberGenerator $numbers,
    ) {}

    /**
     * The caller supplies qualification and capacity validation under the locks owned by this transaction.
     *
     * @param  array{outside_worker_id: string, week_start_date: string, planned_quantity: int}  $expected
     * @param  array<array-key, mixed>  $lines  Submitted line values to validate.
     * @param  Closure(Stock, array<string, int>): void  $validateAllocation
     */
    public function generate(User $supervisor, string $stockId, array $expected, array $lines, Closure $validateAllocation): void
    {
        abort_unless($supervisor->supportedRole() === UserRole::Supervisor && $supervisor->hasVerifiedEmail() &&
            $this->workforce->hasSupervisorProfile($supervisor->user_id), 403);

        $quantities = $this->quantities($lines);
        $total = array_sum($quantities);
        $today = CarbonImmutable::today(Stock::BUSINESS_TIMEZONE);

        try {
            DB::transaction(function () use ($supervisor, $stockId, $expected, $quantities, $total, $today, $validateAllocation): void {
                $stock = Stock::query()->whereKey($stockId)->lockForUpdate()->firstOrFail();
                $zoneId = $this->workforce->lockCurrentZoneId($supervisor->user_id, $today);
                abort_unless($zoneId !== null && $this->workforce->lockWorkerZone($stock->outside_worker_id) === $zoneId, 404);

                $week = CarbonImmutable::parse($stock->getRawOriginal('week_start_date'), Stock::BUSINESS_TIMEZONE);
                $plannedQuantity = (int) $stock->getRawOriginal('planned_quantity');
                if ($stock->outside_worker_id !== $expected['outside_worker_id'] || $week->toDateString() !== $expected['week_start_date'] ||
                    $plannedQuantity !== $expected['planned_quantity']) {
                    throw ValidationException::withMessages(['stock' => 'The weekly Stock changed. Reload it before allocating items.']);
                }
                if ($stock->status !== StockStatus::Planned || $stock->items()->exists()) {
                    throw ValidationException::withMessages(['stock' => 'Only Planned Stocks with no existing items can receive an initial allocation.']);
                }
                if ($this->workforce->lockWorkerZone($stock->outside_worker_id, eligibleOnly: true) !== $zoneId) {
                    throw ValidationException::withMessages(['stock' => 'The outside worker is no longer eligible for allocation.']);
                }
                if (! $week->isMonday() || $week->lessThan($today->startOfWeek(CarbonInterface::MONDAY)) ||
                    ! $this->workforce->coversWeek($supervisor->user_id, $zoneId, $today, $week) ||
                    $this->workforce->hasWeekConflict($supervisor->user_id, $zoneId, $week)) {
                    throw ValidationException::withMessages(['stock' => 'Allocation requires a current or future production week covered by your zone assignment without conflicts.']);
                }
                if ($plannedQuantity !== $total) {
                    throw ValidationException::withMessages(['lines' => 'Total item quantity must equal the planned Stock quantity.']);
                }

                $netTypes = NetType::query()->whereIn('net_type_id', array_keys($quantities))
                    ->orderBy('net_type_id')->sharedLock()->get()->keyBy('net_type_id');
                if ($netTypes->count() !== count($quantities) || $netTypes->contains(fn (NetType $type): bool => $type->status !== NetTypeStatus::Active)) {
                    throw ValidationException::withMessages(['lines' => 'All selected Net Types must exist and be Active.']);
                }

                $validateAllocation($stock, $quantities);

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
            }, 3);
        } catch (UniqueConstraintViolationException $exception) {
            if ($exception->index !== 'stock_items_unique_net_no_key') {
                throw $exception;
            }

            throw ValidationException::withMessages(['stock' => 'The StockItem number sequence conflicts with an existing identifier. Contact an administrator.']);
        }
    }

    /**
     * @param  array<array-key, mixed>  $lines
     * @return array<string, int>
     */
    private function quantities(array $lines): array
    {
        if ($lines === [] || count($lines) > NetNumberGenerator::MAX_BATCH_SIZE) {
            throw ValidationException::withMessages(['lines' => 'Select at least one Net Type within the internal item limit.']);
        }

        $quantities = [];
        $total = 0;
        foreach ($lines as $line) {
            if (! is_array($line) || array_diff(array_keys($line), ['net_type_id', 'quantity']) !== [] ||
                ! is_string($line['net_type_id'] ?? null) || ! Str::isUuid($line['net_type_id']) ||
                ! is_int($line['quantity'] ?? null) || $line['quantity'] < 1 || $line['quantity'] > NetNumberGenerator::MAX_BATCH_SIZE - $total) {
                throw ValidationException::withMessages(['lines' => 'Each line requires a Net Type and a positive whole quantity within the internal item limit.']);
            }

            $id = strtolower($line['net_type_id']);
            if (isset($quantities[$id])) {
                throw ValidationException::withMessages(['lines' => 'Select each Net Type only once.']);
            }

            $quantities[$id] = $line['quantity'];
            $total += $line['quantity'];
        }

        return $quantities;
    }
}
