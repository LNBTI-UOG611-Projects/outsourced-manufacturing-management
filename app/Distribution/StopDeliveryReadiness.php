<?php

namespace App\Distribution;

use App\Manufacturing\WorkerItemCustody;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

final class StopDeliveryReadiness
{
    /** @param Collection<int, stdClass> $stopStocks
     * @param  Collection<string, Collection<int, stdClass>>  $byStock
     * @param  Collection<int, stdClass>  $headers
     * @param  Collection<string, Collection<int, stdClass>>  $lines
     * @param  array<string, array<string, mixed>>  $evidence
     * @return array<string, bool>
     */
    public static function summarize(Collection $stopStocks, Collection $byStock, Collection $headers, Collection $lines, array $evidence, string $id): array
    {
        $stopReady = [];
        foreach ($stopStocks as $stock) {
            $key = $stock->assign_id.':'.$stock->outside_worker_id;
            $stockItems = $byStock->get($stock->stock_id, collect());
            $stockOffers = $headers->where('stock_id', $stock->stock_id)->where('route_assignment_id', $stock->assign_id);
            $short = $accepted = [];
            foreach ($stockOffers as $header) {
                foreach ($lines->get($header->handover_id, collect()) as $line) {
                    if ($header->type === 'company_to_driver' && DriverHandovers::notReceivedLine($header, $line, $id)) {
                        $short[$line->stock_item_id] = true;
                    }
                    if ($header->type === 'driver_to_worker' && $header->from_user_id === $id && DriverHandovers::confirmedOutcome($header, $line, $stock->outside_worker_id)) {
                        $accepted[$line->stock_item_id] = $line->outcome === 'transferred';
                    }
                }
            }
            $ready = $stockItems->isNotEmpty() && $stockItems->count() === (int) $stock->planned_quantity && $stockOffers->where('status', 'pending')->isEmpty();
            foreach ($stockItems as $item) {
                $state = $evidence[$item->item_id];
                $ready = $ready && $state['state'] !== 'needs_review' && ! $state['hasUnscopedTransfer']
                    && ((isset($short[$item->item_id]) && in_array($state['holderKind'], [null, 'company'], true))
                        || (($accepted[$item->item_id] ?? false) && $state['holderKind'] === 'worker' && $state['holder'] === $stock->outside_worker_id
                            && $state['dispatchAssignment'] === $stock->assign_id));
            }
            $stopReady[$key] = ($stopReady[$key] ?? true) && $ready;
        }

        return $stopReady;
    }

    public function forWorker(stdClass $assignment, string $worker, string $driver, bool $lock = true): bool
    {
        $stopStocks = DB::table('iomdms.stocks as s')->where('s.outside_worker_id', $worker)->where('s.status', '<>', 'cancelled')
            ->where(fn ($q) => $q->whereDate('s.week_start_date', $assignment->schedule_date)->orWhereExists(fn ($h) => $h->selectRaw('1')->from('iomdms.stock_handovers as offered')
                ->whereColumn('offered.stock_id', 's.stock_id')->where('offered.route_assignment_id', $assignment->assign_id)->whereIn('offered.type', ['company_to_driver', 'driver_to_worker'])))
            ->orderBy('s.stock_id')->when($lock, fn ($q) => $q->lockForUpdate())->get(['s.stock_id', 's.outside_worker_id', 's.planned_quantity']);
        foreach ($stopStocks as $stock) {
            $stock->assign_id = $assignment->assign_id;
        }
        $items = DB::table('iomdms.stock_items')->whereIn('stock_id', $stopStocks->pluck('stock_id'))->orderBy('item_id')->when($lock, fn ($q) => $q->lockForUpdate())->get();
        foreach ($items as $item) {
            $item->outside_worker_id = $worker;
        }
        $headers = DB::table('iomdms.stock_handovers')->where('route_assignment_id', $assignment->assign_id)->whereIn('stock_id', $stopStocks->pluck('stock_id'))
            ->whereIn('type', ['company_to_driver', 'driver_to_worker'])->orderBy('offered_at')->orderBy('handover_id')->when($lock, fn ($q) => $q->lockForUpdate())->get();
        if ($headers->where('status', 'pending')->isNotEmpty()) {
            return false;
        }
        $lines = DB::table('iomdms.stock_handover_items')->whereIn('handover_id', $headers->pluck('handover_id'))->orderBy('handover_id')->orderBy('stock_item_id')->when($lock, fn ($q) => $q->lockForUpdate())->get()->groupBy('handover_id');
        $ready = self::summarize($stopStocks, $items->groupBy('stock_id'), $headers, $lines, app(WorkerItemCustody::class)->evidence($items), $driver);

        return $ready[$assignment->assign_id.':'.$worker] ?? false;
    }
}
