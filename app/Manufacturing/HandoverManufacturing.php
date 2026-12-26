<?php

namespace App\Manufacturing;

use Carbon\CarbonImmutable;
use stdClass;

final class HandoverManufacturing
{
    /** @return array{status: string, progress: int, completed_at: ?string, classification: string}|null */
    public static function snapshot(stdClass $item, string $classification, CarbonImmutable $at): ?array
    {
        $snapshot = [
            'status' => $item->status,
            'progress' => (int) $item->progress_percent,
            'completed_at' => $item->completed_at,
            'classification' => $classification,
        ];
        if ($item->verified_at !== null || $item->verified_by !== null || $item->monthly_earning_id !== null
            || ! self::valid($snapshot, $at)) {
            return null;
        }

        return $snapshot;
    }

    public static function valid(mixed $snapshot, CarbonImmutable $at): bool
    {
        if (! is_array($snapshot) || count($snapshot) !== 4 || ! is_string($snapshot['classification'] ?? null)
            || ! is_int($snapshot['progress'] ?? null) || ! array_key_exists('completed_at', $snapshot)) {
            return false;
        }

        return match ($snapshot['status'] ?? null) {
            'planned' => $snapshot['progress'] === 0 && $snapshot['completed_at'] === null,
            'in_progress' => $snapshot['progress'] >= 0 && $snapshot['progress'] < 100 && $snapshot['completed_at'] === null,
            'partially_completed', 'not_manufactured' => $snapshot['progress'] >= 0 && $snapshot['progress'] < 100 && $snapshot['completed_at'] === null,
            'completed' => $snapshot['progress'] === 100 && self::completedBy($snapshot['completed_at'], $at),
            default => false,
        };
    }

    public static function completedBy(mixed $timestamp, CarbonImmutable $at): bool
    {
        if (! is_string($timestamp) || preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}(?::\d{2})?)$/D', $timestamp) !== 1) {
            return false;
        }
        try {
            return CarbonImmutable::parse($timestamp)->lessThanOrEqualTo($at);
        } catch (\InvalidArgumentException) {
            return false;
        }
    }

    public static function same(mixed $first, mixed $second): bool
    {
        return is_array($first) && is_array($second)
            && $first['status'] === $second['status'] && $first['progress'] === $second['progress']
            && self::sameTime($first['completed_at'], $second['completed_at']);
    }

    public static function sameTime(?string $first, ?string $second): bool
    {
        return $first === $second || ($first !== null && $second !== null && CarbonImmutable::parse($first)->equalTo(CarbonImmutable::parse($second)));
    }
}
