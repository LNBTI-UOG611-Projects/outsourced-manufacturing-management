<?php

namespace App\Distribution;

use stdClass;

final class DriverReceiptReadiness
{
    /** @param iterable<stdClass> $offers
     * @param  iterable<stdClass>  $lines
     */
    public static function ready(iterable $offers, iterable $lines, string $driver): bool
    {
        $headers = [];
        foreach ($offers as $offer) {
            if (! in_array($offer->status, ['completed', 'partial', 'failed'], true)
                || $offer->receiver_confirmed_at === null || $offer->receiver_confirmed_by !== $driver) {
                return false;
            }
            $headers[$offer->handover_id] = false;
        }
        if ($headers === []) {
            return false;
        }
        foreach ($lines as $line) {
            if (! array_key_exists($line->handover_id, $headers) || ! $line->verification_required
                || $line->verified_by !== $driver || $line->verified_at === null
                || ! in_array($line->outcome, ['transferred', 'not_transferred'], true)
                || (bool) $line->missing !== ($line->outcome === 'not_transferred')) {
                return false;
            }
            $headers[$line->handover_id] = true;
        }

        return ! in_array(false, $headers, true);
    }
}
