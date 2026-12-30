<?php

namespace App\Distribution;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class OpenRouteServiceOptimization
{
    public function __construct(private readonly OpenRouteServiceDirections $directions, private readonly RoadDistanceStopOrder $ordering) {}

    /**
     * @param  list<string>  $ids
     * @param  list<array{latitude: float, longitude: float}>  $points
     * @param  list<string>  $routeKeys
     * @param  list<int>  $quantities  Includes zero for the warehouse.
     * @return array<string, mixed>
     */
    public function suggestRoutes(array $ids, array $points, array $routeKeys, array $quantities): array
    {
        if ($ids === [] || count($points) !== count($ids) + 1 || count(array_unique($ids)) !== count($ids)
            || $points[0] !== SupervisorRoutePlanning::COMPANY || $routeKeys === [] || count($routeKeys) > count($ids)
            || count(array_unique($routeKeys)) !== count($routeKeys) || count($quantities) !== count($points)) {
            throw new RoadPreviewUnavailable('Each configured route requires a different Driver and at least one eligible Worker.', 422);
        }
        foreach ($points as $point) {
            if (! is_finite($point['latitude']) || ! is_finite($point['longitude']) || abs($point['latitude']) > 90 || abs($point['longitude']) > 180) {
                throw new RoadPreviewUnavailable('A Worker has missing or invalid manufacturing-location coordinates.', 422);
            }
        }
        $coordinates = array_map(fn (array $point): array => [$point['longitude'], $point['latitude']], $points);
        $base = config('services.openrouteservice.base_url');
        $key = config('services.openrouteservice.key');
        if (! is_string($base) || ! is_string($key) || $key === '') {
            throw new RoadPreviewUnavailable('Route optimization is not configured.', 503);
        }
        $root = preg_replace('~/v2(?:/.*)?$~', '', rtrim($base, '/'));
        if (! is_string($root)) {
            throw new RoadPreviewUnavailable;
        }
        $identity = hash('sha256', $root.'|'.$key);
        $cache = Cache::store(config('services.openrouteservice.cache_store', 'file'));
        $matrixKey = 'ors:multi-matrix:'.$identity.':'.hash('sha256', json_encode($coordinates, JSON_THROW_ON_ERROR));
        $matrix = $cache->get($matrixKey);
        if (! is_array($matrix)) {
            $size = count($points);
            $matrix = array_fill(0, $size, array_fill(0, $size, 0.0));
            $chunks = array_chunk(range(0, $size - 1), 50);
            foreach ($chunks as $sources) {
                foreach ($chunks as $destinations) {
                    $indices = array_values(array_unique([...$sources, ...$destinations]));
                    $positions = array_flip($indices);
                    $payload = ['locations' => array_map(fn (int $index): array => $coordinates[$index], $indices),
                        'sources' => array_map(fn (int $index): int => $positions[$index], $sources),
                        'destinations' => array_map(fn (int $index): int => $positions[$index], $destinations), 'metrics' => ['distance'], 'units' => 'm'];
                    $blockKey = $matrixKey.':'.hash('sha256', json_encode([$sources, $destinations], JSON_THROW_ON_ERROR));
                    $block = $cache->get($blockKey);
                    if (! is_array($block)) {
                        $raw = $this->request($root.'/v2/matrix/driving-car', $payload);
                        $block = $this->matrix($raw['distances'] ?? null, count($sources), count($destinations));
                        $cache->put($blockKey, $block, 600);
                    }
                    foreach ($sources as $row => $source) {
                        foreach ($destinations as $column => $destination) {
                            $matrix[$source][$destination] = $block[$row][$column];
                        }
                    }
                }
            }
            $cache->put($matrixKey, $matrix, 600);
        }
        $matrix = $this->matrix($matrix, count($points));
        $groups = $this->ordering->balanced($matrix, count($routeKeys), $quantities);
        $routes = [];
        foreach ($groups as $index => $order) {
            if (count($order) > 100) {
                throw new RoadPreviewUnavailable('This plan exceeds the existing 100-stop limit per route. Add another eligible Driver and route.', 422);
            }
            $orderedPoints = [$points[0], ...array_map(fn (int $position): array => $points[$position], $order)];
            $workerIds = array_map(fn (int $position): string => $ids[$position - 1], $order);
            $preview = $this->directions->preview($orderedPoints);
            app(RouteOptimizationEvidence::class)->remember($workerIds, $orderedPoints,
                ['manual' => ['worker_ids' => $workerIds, ...$preview], 'optimized' => ['worker_ids' => $workerIds, ...$preview]]);
            $routes[] = ['key' => $routeKeys[$index], 'worker_ids' => $workerIds, 'net_quantity' => array_sum(array_map(fn (int $position): int => $quantities[$position], $order)), ...$preview];
        }

        return ['routes' => $routes, 'method' => 'Balanced ORS road-distance matrix heuristic',
            'note' => 'Suggestion only, not a global optimum. Score: normalized total road distance + 0.80 distance variation + 1.25 stop-count variation + 0.15 NET-quantity variation (squared coefficients of variation). Uses the existing warehouse-start, last-Worker finish; no return-to-warehouse leg is included.'];
    }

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
            throw new RoadPreviewUnavailable('Routing quota reached. Your planning selections are preserved. Retry after the cooldown.', 429, $until - time());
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
                ->connectTimeout(4)->timeout(20)
                ->retry(2, 200, fn (\Throwable $exception): bool => OpenRouteServiceDirections::transientConnection($exception), throw: false)
                ->post($url, $payload);
        } catch (\Throwable $exception) {
            throw OpenRouteServiceDirections::connectionFailure($exception, str_contains($url, '/matrix/') ? 'matrix' : 'optimization');
        }
        if ($response->status() === 429) {
            $delay = ctype_digit($response->header('Retry-After')) ? (int) $response->header('Retry-After') : 60;
            $delay = max(1, min(3600, $delay));
            $cache->put($cooldown, time() + $delay, $delay);
            throw new RoadPreviewUnavailable('Routing quota reached. Your planning selections are preserved. Retry after the cooldown.', 429, $delay);
        }
        if ($allowUnsupported && in_array($response->status(), [400, 404, 405, 406, 415, 422, 501], true)) {
            return null;
        }
        if (! $response->successful()) {
            throw new RoadPreviewUnavailable(match (true) {
                in_array($response->status(), [401, 403], true) => 'The routing service rejected access. Ask the administrator to check API credentials and endpoint permissions.',
                $response->status() === 413 => 'This routing request exceeds the provider limit. Use fewer stops per route and retry.',
                $response->clientError() => 'The routing service could not calculate these stops. Check the registered Worker locations and retry.',
                default => 'Route optimization is temporarily unavailable. Your planning selections are preserved. Retry to calculate balanced routes.',
            });
        }
        $body = $response->json();
        if (! is_array($body)) {
            throw new RoadPreviewUnavailable('The routing service returned an invalid optimization response.');
        }

        return $body;
    }

    /** @return list<list<float>> */
    private function matrix(mixed $raw, int $size, ?int $columns = null): array
    {
        $columns ??= $size;
        if (! is_array($raw) || ! array_is_list($raw) || count($raw) !== $size) {
            throw new RoadPreviewUnavailable('A road-distance matrix could not be calculated for all selected stops.');
        }
        $matrix = [];
        foreach ($raw as $row) {
            if (! is_array($row) || ! array_is_list($row) || count($row) !== $columns) {
                throw new RoadPreviewUnavailable('A road-distance matrix could not be calculated for all selected stops.');
            }
            $values = [];
            foreach ($row as $distance) {
                if (! is_numeric($distance) || ! is_finite((float) $distance) || $distance < 0 || $distance > 100000000) {
                    throw new RoadPreviewUnavailable('Some selected stops cannot be connected by road. Check Worker locations; your planning selections are preserved.');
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
