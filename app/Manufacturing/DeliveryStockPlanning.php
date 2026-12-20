<?php

namespace App\Manufacturing;

use App\Accounts\SupervisorStaffAccess;
use App\Models\NetType;
use App\Models\Stock;
use App\Models\User;
use App\NetTypeStatus;
use App\StockStatus;
use App\UserRole;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use stdClass;

final class DeliveryStockPlanning
{
    public function __construct(private readonly SupervisorStaffAccess $access, private readonly WeeklyStockWorkforce $workforce) {}

    /** @return array{start: string, end: string} */
    public function upcoming(int $day, ?CarbonImmutable $today = null): array
    {
        $today ??= CarbonImmutable::today(Stock::BUSINESS_TIMEZONE);
        $days = ($day - $today->isoWeekday() + 7) % 7;
        $start = $today->addDays($days === 0 ? 7 : $days);

        return ['start' => $start->toDateString(), 'end' => $start->addWeek()->toDateString()];
    }

    /** @return array{usage: array<string, int>, used: int, maximum: ?int, blocked: ?string} */
    public function usage(string $worker, string $week, ?string $exclude = null): array
    {
        $end = CarbonImmutable::parse($week)->addWeek()->toDateString();
        $stocks = DB::table('iomdms.stocks')->where('outside_worker_id', $worker)->where('week_start_date', '<', $end)
            ->whereRaw('week_start_date + 7 > ?::date', [$week])->when($exclude !== null, fn ($q) => $q->where('stock_id', '<>', $exclude))->get();
        $items = DB::table('iomdms.stock_items')->whereIn('stock_id', $stocks->pluck('stock_id'))->select('stock_id', 'net_type_id')->selectRaw('count(*) AS quantity')->groupBy('stock_id', 'net_type_id')->get()->groupBy('stock_id');
        $usage = [];
        $blocked = null;
        foreach ($stocks as $stock) {
            $children = $items->get($stock->stock_id) ?? collect();
            if ($stock->status === 'cancelled') {
                if ($children->isNotEmpty()) {
                    $blocked = 'Existing cancelled stock contains items and needs review.';
                }

                continue;
            }
            if ($stock->net_type_id !== null) {
                if ($children->isNotEmpty() && ($children->sum('quantity') !== (int) $stock->planned_quantity || $children->contains(fn ($item) => $item->net_type_id !== $stock->net_type_id))) {
                    $blocked = 'Existing stock items need review before further planning.';
                }
                $usage[$stock->net_type_id] = ($usage[$stock->net_type_id] ?? 0) + (int) $stock->planned_quantity;
            } elseif ($children->isEmpty()) {
                $blocked = 'An overlapping legacy draft needs a Net Type before more stock can be planned.';
            } else {
                foreach ($children as $item) {
                    $usage[$item->net_type_id] = ($usage[$item->net_type_id] ?? 0) + (int) $item->quantity;
                }
            }
        }
        $requests = DB::table('iomdms.availability_requests')->where('outside_worker_id', $worker)->where('status', 'approved')
            ->where('week_start_date', '<', $end)->whereRaw('week_start_date + 7 > ?::date', [$week])->get();
        if ($requests->groupBy('week_start_date')->contains(fn ($group) => $group->count() > 1)) {
            $blocked = 'Resolve conflicting approved availability decisions first.';
        }
        if ($requests->contains('request_type', 'unavailable')) {
            $blocked = 'This Worker is unavailable for this delivery week.';
        }
        $maximum = $requests->where('request_type', 'quantity_change')->min('requested_qty');

        return ['usage' => $usage, 'used' => array_sum($usage), 'maximum' => $maximum === null ? null : (int) $maximum, 'blocked' => $blocked];
    }

    public function save(Request $request, ?string $id = null): Stock
    {
        $data = $request->validate([
            'outside_worker_id' => ['required', 'uuid'], 'net_type_id' => ['required', 'uuid'],
            'planned_quantity' => ['required', 'numeric', 'integer', 'min:1', 'max:'.Stock::MAX_PLANNED_QUANTITY],
            'expected_week_start_date' => ['required', 'date_format:Y-m-d'], 'week_start_date' => ['missing'],
            ...$this->versionRules($id !== null),
        ]);

        return DB::transaction(function () use ($request, $id, $data): Stock {
            [$actor, $worker, $zone, $stock] = $this->context($request, $id, $data['outside_worker_id']);
            if ($stock !== null) {
                $this->draft($stock);
                $this->version($stock, $data['expected']);
            }
            $period = $this->upcoming((int) $zone->delivery_day);
            if ($data['expected_week_start_date'] !== $period['start']) {
                $this->invalid('week', 'The delivery week changed. Refresh the page before planning.');
            }
            $this->coverage($actor, $zone->zone_id, $period['start']);
            if (Stock::query()->where('outside_worker_id', $worker->getKey())
                ->whereDate('week_start_date', $period['start'])->where('status', '<>', StockStatus::Cancelled->value)
                ->when($stock !== null, fn ($query) => $query->where('stock_id', '<>', $stock->getKey()))->exists()) {
                $this->invalid('outside_worker_id', 'This Worker already has stock for this delivery week.');
            }
            $net = NetType::query()->whereKey($data['net_type_id'])->sharedLock()->first();
            if ($net === null || $net->status !== NetTypeStatus::Active) {
                $this->invalid('net_type_id', 'Select an active, qualified Net Type.');
            }
            $this->capacity($worker->getKey(), $net->getKey(), $period['start'], (int) $data['planned_quantity'], $stock?->getKey());
            $before = $stock?->getAttributes();
            $stock ??= new Stock;
            $stock->forceFill(['outside_worker_id' => $worker->getKey(), 'net_type_id' => $net->getKey(), 'week_start_date' => $period['start'], 'planned_quantity' => (int) $data['planned_quantity'], 'status' => StockStatus::Planned]);
            $stock->saveOrFail();
            $this->audit($actor, $stock, $before === null ? 'stock.planned' : 'stock.plan_updated', $before);

            return $stock;
        }, 3);
    }

    public function cancel(Request $request, string $id): void
    {
        $data = $request->validate($this->versionRules(true) + ['confirmed' => ['accepted']]);
        DB::transaction(function () use ($request, $id, $data): void {
            [$actor, , , $stock] = $this->context($request, $id);
            abort_unless($stock instanceof Stock, 404);
            $this->draft($stock);
            $this->version($stock, $data['expected']);
            $old = $stock->getAttributes();
            $stock->status = StockStatus::Cancelled;
            $stock->saveOrFail();
            $this->audit($actor, $stock, 'stock.cancelled', $old);
        }, 3);
    }

    public function assign(Request $request, string $id): void
    {
        $data = $request->validate($this->versionRules(true) + ['confirmed' => ['accepted']]);
        DB::transaction(function () use ($request, $id, $data): void {
            if (DB::transactionLevel() === 1) {
                DB::statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            }
            [$actor, , , $stock] = $this->context($request, $id);
            abort_unless($stock instanceof Stock, 404);
            $this->draft($stock);
            $this->version($stock, $data['expected']);
            if ($stock->net_type_id === null) {
                $this->invalid('stock', 'Edit this legacy draft and select a Net Type first.');
            }
            $net = NetType::query()->whereKey($stock->net_type_id)->sharedLock()->firstOrFail();
            app(GenerateStockItems::class)->generate($actor, $id, [
                'outside_worker_id' => $stock->outside_worker_id, 'week_start_date' => $stock->week_start_date->toDateString(), 'planned_quantity' => (int) $stock->getRawOriginal('planned_quantity'),
            ], [['net_type_id' => $net->getKey(), 'quantity' => (int) $stock->getRawOriginal('planned_quantity')]], [$net->getKey() => $net->unit_mfg_price], $request);
            $stock->refresh();
            $this->audit($actor, $stock, 'stock.nets_assigned', null);
        }, 3);
    }

    /** @param array<string, int> $quantities */
    public function checkAssignment(Request $request, Stock $stock, string $zoneId, array $quantities): void
    {
        $actor = $this->access->actor($request, lock: true);
        $target = User::query()->whereKey($stock->outside_worker_id)->sharedLock()->firstOrFail();
        DB::table('iomdms.company_staff')->where('user_id', $target->getKey())->sharedLock()->first();
        abort_unless($target->supportedRole() === UserRole::Worker && $this->access->verified($target), 404);
        if (count($quantities) !== 1 || ! isset($quantities[$stock->net_type_id])) {
            $this->invalid('lines', 'Every item must use the planned Net Type. Mixed types are not allowed.');
        }
        $zone = DB::table('iomdms.zones')->where('zone_id', $zoneId)->firstOrFail();
        $upcoming = $this->upcoming((int) $zone->delivery_day)['start'];
        $today = CarbonImmutable::today(Stock::BUSINESS_TIMEZONE);
        $current = $today->subDays(($today->isoWeekday() - (int) $zone->delivery_day + 7) % 7)->toDateString();
        if (! in_array($stock->week_start_date->toDateString(), [$current, $upcoming], true)) {
            $this->invalid('week', 'Only a current or upcoming delivery week can receive Nets.');
        }
        $this->coverage($actor, $zoneId, $stock->week_start_date->toDateString());
        $this->capacity($target->getKey(), $stock->net_type_id, $stock->week_start_date->toDateString(), (int) $stock->getRawOriginal('planned_quantity'), $stock->getKey());
    }

    /** @return array{User, User, stdClass, ?Stock} */
    private function context(Request $request, ?string $id, ?string $workerId = null): array
    {
        DB::select('SELECT pg_advisory_xact_lock(?)', [81219001]);
        $stock = $id === null ? null : Stock::query()->lockForUpdate()->findOrFail($id);
        $actor = $this->access->actor($request);
        $zoneId = $this->workforce->lockCurrentZoneId($actor->getKey(), CarbonImmutable::today(Stock::BUSINESS_TIMEZONE));
        abort_unless($zoneId !== null && $this->access->currentAssignments($actor)->where('zone_id', $zoneId)->exists(), 403);
        if ($stock !== null) {
            abort_unless($this->workforce->lockAllocationWorker($stock->outside_worker_id) === $zoneId, 404);
        }
        $workerId ??= $stock?->outside_worker_id;
        abort_unless($workerId !== null && $this->workforce->lockAllocationWorker($workerId) === $zoneId, 404);
        $actor = $this->access->actor($request, lock: true);
        $target = User::query()->whereKey($workerId)->sharedLock()->firstOrFail();
        DB::table('iomdms.company_staff')->where('user_id', $workerId)->sharedLock()->first();
        abort_unless($target->supportedRole() === UserRole::Worker && $this->access->verified($target), 404);

        return [$actor, $target, DB::table('iomdms.zones')->where('zone_id', $zoneId)->firstOrFail(), $stock];
    }

    public function capacity(string $worker, string $net, string $week, int $quantity, ?string $exclude = null): void
    {
        $skill = DB::table('iomdms.worker_qualifications')->where('outside_worker_id', $worker)->where('net_type_id', $net)->where('status', 'qualified')->sharedLock()->first();
        if ($skill === null) {
            $this->invalid('net_type_id', 'This Worker is not qualified for this Net Type.');
        }
        $usage = $this->usage($worker, $week, $exclude);
        if ($usage['blocked'] !== null) {
            $this->invalid('planned_quantity', $usage['blocked']);
        }
        if ($quantity > (int) $skill->weekly_capacity - ($usage['usage'][$net] ?? 0) || ($usage['maximum'] !== null && $quantity > $usage['maximum'] - $usage['used'])) {
            $this->invalid('planned_quantity', 'Quantity exceeds the remaining weekly capacity.');
        }
    }

    private function coverage(User $actor, string $zone, string $week): void
    {
        $today = CarbonImmutable::today(Stock::BUSINESS_TIMEZONE);
        $start = CarbonImmutable::parse($week, Stock::BUSINESS_TIMEZONE);
        if (! $this->access->currentAssignments($actor)->where('zone_id', $zone)->exists() || ! $this->workforce->coversWeek($actor->getKey(), $zone, $today, $start) || $this->workforce->hasWeekConflict($actor->getKey(), $zone, $start)) {
            $this->invalid('week', 'Your zone assignment must cover the complete delivery week without conflicts.');
        }
    }

    private function draft(Stock $stock): void
    {
        if ($stock->status !== StockStatus::Planned || $stock->items()->exists()) {
            $this->invalid('stock', 'Assigned Nets are fixed. Only an unassigned planned stock can be changed or cancelled.');
        }
    }

    /** @param array<string, mixed> $expected */
    private function version(Stock $stock, array $expected): void
    {
        if ($stock->outside_worker_id !== $expected['outside_worker_id'] || $stock->net_type_id !== $expected['net_type_id'] || $stock->week_start_date->toDateString() !== $expected['week_start_date'] || (int) $stock->getRawOriginal('planned_quantity') !== (int) $expected['planned_quantity']) {
            $this->invalid('stock', 'This plan changed. Refresh the page and review it.');
        }
    }

    /** @return array<string, list<string>> */
    private function versionRules(bool $required): array
    {
        return $required ? ['expected' => ['required', 'array:outside_worker_id,net_type_id,week_start_date,planned_quantity'], 'expected.outside_worker_id' => ['required', 'uuid'], 'expected.net_type_id' => ['present', 'nullable', 'uuid'], 'expected.week_start_date' => ['required', 'date_format:Y-m-d'], 'expected.planned_quantity' => ['required', 'integer', 'min:1']] : ['expected' => ['missing']];
    }

    /** @param array<string, mixed>|null $old */
    private function audit(User $actor, Stock $stock, string $action, ?array $old): void
    {
        DB::table('iomdms.audit_logs')->insert(['actor_user_id' => $actor->getKey(), 'entity_type' => 'stocks', 'entity_id' => $stock->getKey(), 'action' => $action, 'old_values' => $old === null ? null : json_encode($old, JSON_THROW_ON_ERROR), 'new_values' => json_encode($stock->getAttributes(), JSON_THROW_ON_ERROR)]);
    }

    private function invalid(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
