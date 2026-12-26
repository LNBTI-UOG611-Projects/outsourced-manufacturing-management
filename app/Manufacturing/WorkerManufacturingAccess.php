<?php

namespace App\Manufacturing;

use App\Distribution\DriverHandovers;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

final class WorkerManufacturingAccess
{
    /** @param list<string> $ids
     * @return array<string, list<string>>
     */
    public function confirmations(array $ids, string $worker): array
    {
        $rows = DB::table('iomdms.stock_handover_items as line')->join('iomdms.stock_handovers as h', 'h.handover_id', '=', 'line.handover_id')
            ->whereIn('line.stock_item_id', $ids)->where('h.type', 'driver_to_worker')->where('h.protocol_version', 1)
            ->where('h.to_user_id', $worker)->where('h.receiver_confirmed_by', $worker)->whereIn('h.status', ['completed', 'partial'])
            ->get(['line.stock_item_id', 'line.outcome', 'line.missing', 'line.verified_by', 'line.verified_at', 'line.verification_required', 'h.to_user_id', 'h.protocol_version', 'h.status', 'h.receiver_confirmed_by', 'h.receiver_confirmed_at']);
        $result = [];
        foreach ($rows as $row) {
            if ($row->outcome === 'transferred' && DriverHandovers::confirmedOutcome($row, $row, $worker)) {
                $result[$row->stock_item_id][] = $row->receiver_confirmed_at;
            }
        }

        return $result;
    }

    /** @param array<string, mixed> $evidence
     * @param  list<string>  $times
     */
    public function received(array $evidence, array $times, string $worker): bool
    {
        return $evidence['worker_state'] === 'with_worker' && $evidence['holderKind'] === 'worker' && $evidence['holder'] === $worker
            && $this->confirmedReceipt($evidence, $times);
    }

    /**
     * Prior independent Worker receipt remains readable after a legitimate collection/return, never writable.
     *
     * @param  array<string, mixed>  $evidence
     * @param  list<string>  $times
     */
    public function confirmedReceipt(array $evidence, array $times): bool
    {
        return $evidence['state'] !== 'needs_review' && ! $evidence['hasUnscopedTransfer'] && $evidence['deliveredAt'] !== null
            && collect($times)->contains(fn (string $at): bool => CarbonImmutable::parse($at)->equalTo(CarbonImmutable::parse($evidence['deliveredAt'])));
    }

    /** @param Collection<int, stdClass> $items
     * @return Collection<int, stdClass>
     */
    public function owned(Collection $items, string $worker): Collection
    {
        $proof = $this->confirmations(array_values($items->map(fn (stdClass $item): string => $item->item_id)->all()), $worker);
        $evidence = app(WorkerItemCustody::class)->evidence($items);

        return $items->filter(fn (stdClass $item): bool => $this->received($evidence[$item->item_id], $proof[$item->item_id] ?? [], $worker))->values();
    }
}
