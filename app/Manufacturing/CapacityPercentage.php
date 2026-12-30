<?php

namespace App\Manufacturing;

final class CapacityPercentage
{
    public static function basisPoints(string|int|float $percent): int
    {
        $value = (string) $percent;
        if (preg_match('/\A[0-9]{1,3}(?:\.[0-9]{1,2})?\z/D', $value) !== 1) {
            throw new \InvalidArgumentException('Enter a percentage from 0 to 100 with at most two decimal places.');
        }
        $parts = explode('.', $value);
        $points = (int) $parts[0] * 100 + (int) str_pad($parts[1] ?? '', 2, '0');
        if ($points > 10000) {
            throw new \InvalidArgumentException('Capacity cannot exceed 100%.');
        }

        return $points;
    }

    public static function effective(int $normal, string|int|float $percent): int
    {
        return intdiv($normal * self::basisPoints($percent), 10000);
    }
}
