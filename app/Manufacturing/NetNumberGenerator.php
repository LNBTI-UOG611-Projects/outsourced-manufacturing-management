<?php

namespace App\Manufacturing;

use App\Models\Stock;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class NetNumberGenerator
{
    /** @return list<string> */
    public function issue(int $quantity): array
    {
        if ($quantity < 1 || $quantity > Stock::MAX_PLANNED_QUANTITY) {
            throw new InvalidArgumentException('Invalid number of StockItem identifiers to issue.');
        }

        try {
            $issued = DB::query()->fromRaw('generate_series(1, ?::integer) AS issued(position)', [$quantity])
                ->selectRaw("nextval('iomdms.stock_item_net_no_seq')::text AS serial")->orderBy('position')
                ->pluck('serial');
        } catch (QueryException $exception) {
            if (! in_array((string) $exception->getCode(), ['42P01', '2200H'], true)) {
                throw $exception;
            }

            throw new StockItemNumberUnavailable('The StockItem number sequence is unavailable or exhausted.', previous: $exception);
        }

        return array_values($issued->map(static fn (string $serial): string => 'NET-'.str_pad($serial, 6, '0', STR_PAD_LEFT))->all());
    }
}
