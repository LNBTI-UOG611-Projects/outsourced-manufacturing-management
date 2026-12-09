<?php

namespace App\Manufacturing;

final class PieceRate
{
    public const PATTERN = '/\A(?:0*[0-9]{1,10}(?:\.[0-9]{1,2})?|\.[0-9]{1,2})\z/';

    public static function normalize(mixed $value): ?string
    {
        if ((! is_string($value) && ! is_int($value)) || preg_match(self::PATTERN, (string) $value) !== 1) {
            return null;
        }

        [$whole, $fraction] = array_pad(explode('.', (string) $value, 2), 2, '');

        return (ltrim($whole, '0') ?: '0').'.'.str_pad($fraction, 2, '0');
    }
}
