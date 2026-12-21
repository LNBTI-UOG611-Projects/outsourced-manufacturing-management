<?php

namespace App\Distribution;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class OpenRouteServiceOptimization
{
    public function __construct(private readonly OpenRouteServiceDirections $directions, private readonly RoadDistanceStopOrder $ordering) {}

    /** @param list<string> $ids
     * @param  list<array{latitude: float, longitude: float}>  $points
     * @return array<string, mixed>
     */
    public function suggest(array $ids, array $points): array
    {
        if (count($ids) < 2 || count($ids) > 20 || count($points) !== count($ids) + 1 || count(array_unique($ids)) !== count($ids)
            || $points[0] !== SupervisorRoutePlanning::COMPANY) {
            throw new RoadPreviewUnavailable('Select between 2 and 20 different Worker stops to optimize.', 422);
        }
        $manual = $this->directions->preview($points);
        $coordinates = array_map(fn (array $point): array => [$point['longitude'], $point['latitude']], $points);
        $base = config('services.openrouteservice.base_url');
        $key = config('services.openrouteservice.key');
        if (! is_string($base) || ! is_string($key)) {
            throw new RoadPreviewUnavailable('Route optimization is not configured.', 503);
        }
        $root = preg_replace('~/v2(?:/.*)?$~', '', rtrim($base, '/'));
        if (! is_string($root)) {
            throw new RoadPreviewUnavailable;
        }
        $identity = hash('sha256', $root.'|'.$key);
        $cache = Cache::store(config('services.openrouteservice.cache_store', 'file'));
        $cacheKey = 'ors:optimization:'.$identity.':'.hash('sha256', json_encode([$ids, $coordinates], JSON_THROW_ON_ERROR));
        $cached = $cache->get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }
        $matrixKey = 'ors:distance-matrix:'.$identity.':'.hash('sha256', json_encode($coordinates, JSON_THROW_ON_ERROR));
        $raw = $cache->get($matrixKey);
        if (! is_array($raw)) {
            $raw = $this->request($root.'/v2/matrix/driving-car', ['locations' => $coordinates, 'metrics' => ['distance'], 'units' => 'm']);
        }
        $matrix = $this->matrix($raw['distances'] ?? null, count($points));
        $cache->put($matrixKey, ['distances' => $matrix], 120);
        $providerOrder = null;
        $unsupportedKey = 'ors:optimization-unsupported:'.$identity;
        if (! $cache->get($unsupportedKey)) {
            $jobs = [];
            foreach ($ids as $index => $id) {
                $jobs[] = ['id' => $index + 1, 'location_index' => $index + 1];
            }
            $costs = array_map(fn (array $row): array => array_map(fn (float $distance): int => (int) round($distance), $row), $matrix);
            $response = $this->request($root.'/optimization', ['jobs' => $jobs,
                'vehicles' => [['id' => 1, 'profile' => 'driving-car', 'start_index' => 0]], 'matrix' => $costs], true);
            if ($response === null) {
                $cache->put($unsupportedKey, true, 900);
            } else {
                $providerOrder = $this->providerOrder($response, count($ids));
            }
        }
        $order = $this->ordering->suggest($matrix);
        $method = count($ids) <= 12 ? 'Exact open-path search on ORS road-distance matrix' : 'Road-distance matrix heuristic (not a guaranteed global optimum)';
        if ($providerOrder !== null && $this->ordering->distance($providerOrder, $matrix) < $this->ordering->distance($order, $matrix)) {
            $order = $providerOrder;
            $method = 'ORS optimization with custom road-distance costs';
        }
        $manualOrder = range(1, count($ids));
        if ($this->ordering->distance($order, $matrix) >= $this->ordering->distance($manualOrder, $matrix) - 0.01) {
            $order = $manualOrder;
        }
        $orderedPoints = [$points[0]];
        foreach ($order as $index) {
            $orderedPoints[] = $points[$index];
        }
        $optimized = $order === $manualOrder ? $manual : $this->directions->preview($orderedPoints);
        if ($optimized['distance_km'] >= $manual['distance_km']) {
            $order = $manualOrder;
            $optimized = $manual;
        }
        $suggestedIds = array_map(fn (int $index): string => $ids[$index - 1], $order);
        $result = ['manual' => ['worker_ids' => $ids, ...$manual], 'optimized' => ['worker_ids' => $suggestedIds, ...$optimized],
            'improved' => $suggestedIds !== $ids, 'method' => $method,
            'note' => 'Minimizes stop-order cost using road distances between driving-car locations; not a guarantee of the shortest possible roads. Starts at the warehouse and ends at the last Worker.'];
        $cache->put($cacheKey, $result, 120);

        return $result;
    }

    /** @param array<string, mixed> $payload
     * @return array<string, mixed>|null
     */
    private function request(string $url, array $payload, bool $allowUnsupported = false): ?array
    {
        $key = config('services.openrouteservice.key');
        $parts = parse_url($url);
        if (! is_string($key) || $key === '' || $parts === false || ($parts['scheme'] ?? '') !== 'https'
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new RoadPreviewUnavailable('Route optimization configuration needs attention.', 503);
        }
        $cache = Cache::store(config('services.openrouteservice.cache_store', 'file'));
        $cooldown = 'ors:optimization-cooldown:'.hash('sha256', $parts['host'].'|'.$key);
        $until = $cache->get($cooldown);
        if (is_int($until) && $until > time()) {
            throw new RoadPreviewUnavailable('Optimization quota reached. Keep the manual route or retry after the cooldown.', 429, $until - time());
        }
        $options = ['allow_redirects' => false];
        $ca = config('services.openrouteservice.ca_bundle');
        if (is_string($ca) && $ca !== '') {
            if (! is_file($ca) || ! is_readable($ca)) {
                throw new RoadPreviewUnavailable('Route optimization certificate configuration needs attention.', 503);
            }
            $options['verify'] = $ca;
        }
        try {
            $response = Http::withHeaders(['Authorization' => $key])->acceptJson()->asJson()->withOptions($options)
                ->connectTimeout(4)->timeout(20)->post($url, $payload);
        } catch (\Throwable) {
            throw new RoadPreviewUnavailable('Optimization could not reach the routing service. Your manual route is unchanged.');
        }
        if ($response->status() === 429) {
            $delay = ctype_digit($response->header('Retry-After')) ? (int) $response->header('Retry-After') : 60;
            $delay = max(1, min(3600, $delay));
            $cache->put($cooldown, time() + $delay, $delay);
            throw new RoadPreviewUnavailable('Optimization quota reached. Keep the manual route or retry after the cooldown.', 429, $delay);
        }
        if ($allowUnsupported && in_array($response->status(), [400, 404, 405, 406, 415, 422, 501], true)) {
            return null;
        }
        if (! $response->successful()) {
            throw new RoadPreviewUnavailable('Optimization is unavailable for these stops. Your manual route is unchanged.');
        }
        $body = $response->json();
        if (! is_array($body)) {
            throw new RoadPreviewUnavailable('The routing service returned an invalid optimization response.');
        }

        return $body;
    }

    /** @return list<list<float>> */
    private function matrix(mixed $raw, int $size): array
    {
        if (! is_array($raw) || ! array_is_list($raw) || count($raw) !== $size) {
            throw new RoadPreviewUnavailable('A road-distance matrix could not be calculated for all selected stops.');
        }
        $matrix = [];
        foreach ($raw as $row) {
            if (! is_array($row) || ! array_is_list($row) || count($row) !== $size) {
                throw new RoadPreviewUnavailable('A road-distance matrix could not be calculated for all selected stops.');
            }
            $values = [];
            foreach ($row as $distance) {
                if (! is_numeric($distance) || ! is_finite((float) $distance) || $distance < 0 || $distance > 100000000) {
                    throw new RoadPreviewUnavailable('Some selected stops cannot be connected by road. Your manual route is unchanged.');
                }
                $values[] = (float) $distance;
            }
            $matrix[] = $values;
        }

        return $matrix;
    }

    /** @param array<string, mixed> $response
     * @return list<int>|null
     */
    private function providerOrder(array $response, int $count): ?array
    {
        if (($response['code'] ?? null) !== 0 || ! empty($response['unassigned']) || ! is_array($response['routes'] ?? null) || count($response['routes']) !== 1) {
            return null;
        }
        $steps = $response['routes'][0]['steps'] ?? null;
        if (! is_array($steps) || ($steps[0]['type'] ?? '') !== 'start' || ($steps[0]['location_index'] ?? null) !== 0) {
            return null;
        }
        $order = [];
        foreach ($steps as $step) {
            if (($step['type'] ?? '') === 'job') {
                if (! is_int($step['id'] ?? null)) {
                    return null;
                }
                $order[] = $step['id'];
            }
        }
        $sorted = $order;
        sort($sorted);

        return $sorted === range(1, $count) ? $order : null;
    }
}
