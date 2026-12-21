<?php

namespace App\Distribution;

use Illuminate\Support\Facades\Cache;

final class RouteOptimizationEvidence
{
    /** @param list<string> $ids
     * @param  list<array{latitude: float, longitude: float}>  $points
     * @param  array<string, mixed>  $result
     */
    public function remember(array $ids, array $points, array $result): void
    {
        $recommended = $result['optimized']['worker_ids'] ?? null;
        $key = $this->context($ids, $points);
        if ($key === null || ! is_array($recommended) || ! array_is_list($recommended)) {
            return;
        }
        $sorted = $recommended;
        sort($sorted, SORT_STRING);
        $expected = $ids;
        sort($expected, SORT_STRING);
        if ($sorted !== $expected) {
            return;
        }
        try {
            Cache::store(config('services.openrouteservice.cache_store', 'file'))->put($this->recommendationKey($key, $recommended), $recommended, 1800);
            $this->rememberPreview($ids, $points, $result['manual'] ?? []);
            $byId = array_combine($ids, array_slice($points, 1));
            $orderedPoints = [$points[0]];
            foreach ($recommended as $id) {
                $orderedPoints[] = $byId[$id];
            }
            $this->rememberPreview($recommended, $orderedPoints, $result['optimized']);
        } catch (\Throwable) {
            // Missing cache evidence must not turn a manual route into an optimized one.
        }
    }

    /** @param list<string> $ids
     * @param  list<array{latitude: float, longitude: float}>  $points
     * @param  array<string, mixed>  $preview
     */
    public function rememberPreview(array $ids, array $points, array $preview): void
    {
        $key = $this->context($ids, $points);
        $distance = $preview['distance_km'] ?? null;
        $duration = $preview['duration_seconds'] ?? null;
        if ($key === null || ! is_numeric($distance) || ! is_numeric($duration)
            || ! is_finite((float) $distance) || ! is_finite((float) $duration) || $distance < 0 || $duration < 0) {
            return;
        }
        try {
            Cache::store(config('services.openrouteservice.cache_store', 'file'))->put($this->previewKey($key, $ids),
                ['distance_km' => (float) $distance, 'duration_seconds' => (float) $duration], 1800);
        } catch (\Throwable) {
            // A failed optional preview cache never blocks route creation.
        }
    }

    /** @param list<string> $ids
     * @param  list<array{latitude: float, longitude: float}>  $points
     * @return array{optimization_status: string, planned_dist_km: ?float, estimated_duration_min: ?int}
     */
    public function savedState(array $ids, array $points): array
    {
        $state = ['optimization_status' => 'not_optimized', 'planned_dist_km' => null, 'estimated_duration_min' => null];
        $key = $this->context($ids, $points);
        if ($key === null) {
            return $state;
        }
        try {
            $cache = Cache::store(config('services.openrouteservice.cache_store', 'file'));
            if ($cache->get($this->recommendationKey($key, $ids)) === $ids) {
                $state['optimization_status'] = 'optimized';
            }
            $preview = $cache->get($this->previewKey($key, $ids));
            if (is_array($preview)) {
                $state['planned_dist_km'] = round($preview['distance_km'], 2);
                $state['estimated_duration_min'] = (int) ceil($preview['duration_seconds'] / 60);
            }
        } catch (\Throwable) {
            return ['optimization_status' => 'not_optimized', 'planned_dist_km' => null, 'estimated_duration_min' => null];
        }

        return $state;
    }

    /** @param list<string> $ids
     * @param  list<array{latitude: float, longitude: float}>  $points
     */
    private function context(array $ids, array $points): ?string
    {
        if ($ids === [] || count($points) !== count($ids) + 1 || count(array_unique($ids)) !== count($ids)
            || $points[0] !== SupervisorRoutePlanning::COMPANY) {
            return null;
        }
        $locations = array_combine($ids, array_slice($points, 1));
        ksort($locations, SORT_STRING);

        return hash('sha256', json_encode(['driving-car:distance:open-path:v1', $points[0], $locations], JSON_THROW_ON_ERROR));
    }

    /** @param list<string> $ids */
    private function recommendationKey(string $context, array $ids): string
    {
        return 'route-recommendation:'.$context.':'.hash('sha256', json_encode($ids, JSON_THROW_ON_ERROR));
    }

    /** @param list<string> $ids */
    private function previewKey(string $context, array $ids): string
    {
        return 'route-road-preview:'.$context.':'.hash('sha256', json_encode($ids, JSON_THROW_ON_ERROR));
    }
}
