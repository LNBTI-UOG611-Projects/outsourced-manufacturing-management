<?php

namespace App\Distribution;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class OpenRouteServiceDirections
{
    public static function transientConnection(\Throwable $exception): bool
    {
        return $exception instanceof ConnectionException && ! in_array(self::transportCode($exception), [35, 51, 58, 60, 77, 83, 90, 91], true);
    }

    private static function transportCode(\Throwable $exception): ?int
    {
        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            if (preg_match('/\bcURL error ([0-9]{1,3}):/', $current->getMessage(), $match) === 1) {
                return (int) $match[1];
            }
        }

        return null;
    }

    public static function connectionFailure(\Throwable $exception, string $operation): RoadPreviewUnavailable
    {
        $code = self::transportCode($exception);
        $category = match (true) {
            in_array($code, [35, 51, 58, 60, 77, 83, 90, 91], true) => 'tls',
            $code === 6 => 'dns', $code === 7 => 'connect', $code === 28 => 'timeout',
            $exception instanceof ConnectionException => 'connection', default => 'client',
        };
        Log::notice('ORS preview request failed.', ['operation' => $operation, 'category' => $category, 'transport_code' => $code]);
        $message = match ($category) {
            'tls' => 'The routing service TLS certificate could not be verified. Ask the administrator to check the trusted CA configuration.',
            'dns' => 'The routing service hostname could not be resolved. Check the connection and retry.',
            'timeout' => 'The routing service timed out. Your planning selections are preserved. Retry to calculate routes.',
            default => 'Route optimization is temporarily unavailable. Your planning selections are preserved. Retry to calculate balanced routes.',
        };

        return new RoadPreviewUnavailable($message, $category === 'timeout' ? 504 : 503);
    }

    /**
     * @param  list<array{latitude: float, longitude: float}>  $points
     * @return array{geometry: array{type: string, coordinates: list<array{float, float}>}, distance_km: float, duration_seconds: float}
     */
    public function preview(array $points): array
    {
        if (count($points) > 50) {
            if (count($points) > 101) {
                throw new RoadPreviewUnavailable('A road preview supports the existing maximum of 100 Worker stops.', 422);
            }
            $geometry = [];
            $distance = 0.0;
            $duration = 0.0;
            for ($offset = 0; $offset < count($points) - 1; $offset += 49) {
                $segment = $this->preview(array_slice($points, $offset, 50));
                $coordinates = $segment['geometry']['coordinates'];
                if ($geometry !== [] && end($geometry) === $coordinates[0]) {
                    array_shift($coordinates);
                }
                array_push($geometry, ...$coordinates);
                $distance += $segment['distance_km'];
                $duration += $segment['duration_seconds'];
            }

            return ['geometry' => ['type' => 'LineString', 'coordinates' => $geometry], 'distance_km' => round($distance, 3), 'duration_seconds' => $duration];
        }
        $key = config('services.openrouteservice.key');
        $base = config('services.openrouteservice.base_url');
        if (! is_string($key) || trim($key) === '' || ! is_string($base)) {
            throw new RoadPreviewUnavailable('Road preview is not configured. Contact your administrator.', 503);
        }
        $parts = parse_url($base);
        if ($parts === false || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new RoadPreviewUnavailable('Road preview configuration needs attention.', 503);
        }
        if (count($points) < 2) {
            throw new RoadPreviewUnavailable('Select between 1 and 49 Worker stops for a road preview.', 422);
        }
        $coordinates = [];
        foreach ($points as $point) {
            if (! is_finite($point['latitude']) || ! is_finite($point['longitude']) || abs($point['latitude']) > 90 || abs($point['longitude']) > 180) {
                throw new RoadPreviewUnavailable('A stop has invalid GPS coordinates.', 422);
            }
            $coordinates[] = [$point['longitude'], $point['latitude']];
        }
        $base = rtrim($base, '/');
        $url = match (true) {
            str_ends_with($base, '/v2/directions/driving-car/geojson') => $base,
            str_ends_with($base, '/v2/directions/driving-car') => $base.'/geojson',
            str_ends_with($base, '/v2/directions') => $base.'/driving-car/geojson',
            str_ends_with($base, '/v2') => $base.'/directions/driving-car/geojson',
            default => $base.'/v2/directions/driving-car/geojson',
        };
        $cache = Cache::store(config('services.openrouteservice.cache_store', 'file'));
        $identity = hash('sha256', $url.'|'.$key);
        $cooldown = 'ors:cooldown:'.$identity;
        $until = $cache->get($cooldown);
        if (is_int($until) && $until > time()) {
            throw new RoadPreviewUnavailable('Road preview rate limit reached. Please wait before retrying.', 429, $until - time());
        }
        $cacheKey = 'ors:directions:'.$identity.':'.hash('sha256', json_encode($coordinates, JSON_THROW_ON_ERROR));
        $cached = $cache->get($cacheKey);
        if (is_array($cached)) {
            return $this->normalize($cached['geometry'] ?? null, $cached['summary'] ?? null);
        }
        $options = ['allow_redirects' => false];
        $caBundle = config('services.openrouteservice.ca_bundle');
        if (is_string($caBundle) && $caBundle !== '') {
            if (! is_file($caBundle) || ! is_readable($caBundle)) {
                throw new RoadPreviewUnavailable('Road preview certificate configuration needs attention.', 503);
            }
            $options['verify'] = $caBundle;
        }
        try {
            $response = Http::withHeaders(['Authorization' => $key])->accept('application/geo+json')->asJson()
                ->connectTimeout(4)->timeout(15)->withOptions($options)
                ->retry(2, 200, fn (\Throwable $exception): bool => self::transientConnection($exception), throw: false)
                ->post($url, ['coordinates' => $coordinates, 'instructions' => false, 'units' => 'm']);
        } catch (\Throwable $exception) {
            throw self::connectionFailure($exception, 'directions');
        }
        if ($response->status() === 429) {
            $header = $response->header('Retry-After');
            $delay = ctype_digit($header) ? (int) $header : 60;
            $delay = max(1, min(3600, $delay));
            $cache->put($cooldown, time() + $delay, $delay);
            throw new RoadPreviewUnavailable('Road preview rate limit reached. Please wait before retrying.', 429, $delay);
        }
        if (! $response->successful()) {
            throw new RoadPreviewUnavailable($response->clientError() && ! in_array($response->status(), [401, 403], true)
                ? 'No driving route could be found for these stops. Check the registered locations or try fewer stops.'
                : 'Road preview is temporarily unavailable. Please try again.');
        }
        $geometry = $response->json('features.0.geometry');
        $summary = $response->json('features.0.properties.summary');
        $result = $this->normalize($geometry, $summary);
        $cache->put($cacheKey, ['geometry' => $result['geometry'], 'summary' => ['distance' => $result['distance_km'] * 1000, 'duration' => $result['duration_seconds']]], 120);

        return $result;
    }

    /** @return array{geometry: array{type: string, coordinates: list<array{float, float}>}, distance_km: float, duration_seconds: float} */
    private function normalize(mixed $geometry, mixed $summary): array
    {
        if (! is_array($geometry) || ($geometry['type'] ?? '') !== 'LineString' || ! is_array($geometry['coordinates'] ?? null)
            || count($geometry['coordinates']) < 2 || count($geometry['coordinates']) > 100000 || ! array_is_list($geometry['coordinates'])
            || ! is_array($summary) || ! is_numeric($summary['distance'] ?? null) || ! is_numeric($summary['duration'] ?? null)
            || ! is_finite((float) $summary['distance']) || ! is_finite((float) $summary['duration']) || $summary['distance'] < 0 || $summary['duration'] < 0) {
            throw new RoadPreviewUnavailable('The routing service returned an incomplete preview. Please retry.');
        }
        $line = [];
        foreach ($geometry['coordinates'] as $coordinate) {
            if (! is_array($coordinate) || ! is_numeric($coordinate[0] ?? null) || ! is_numeric($coordinate[1] ?? null)
                || ! is_finite((float) $coordinate[0]) || ! is_finite((float) $coordinate[1]) || abs((float) $coordinate[0]) > 180 || abs((float) $coordinate[1]) > 90) {
                throw new RoadPreviewUnavailable('The routing service returned invalid geometry. Please retry.');
            }
            $line[] = [(float) $coordinate[0], (float) $coordinate[1]];
        }
        $result = ['geometry' => ['type' => 'LineString', 'coordinates' => $line],
            'distance_km' => round((float) $summary['distance'] / 1000, 3), 'duration_seconds' => (float) $summary['duration']];

        return $result;
    }
}
