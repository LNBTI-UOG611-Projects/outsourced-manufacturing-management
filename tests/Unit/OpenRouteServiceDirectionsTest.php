<?php

use App\Distribution\OpenRouteServiceDirections;
use App\Distribution\RoadPreviewUnavailable;
use App\Distribution\SupervisorRoutePlanning;
use App\Models\User;
use Illuminate\Http\Client\Request as OutgoingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    config(['services.openrouteservice.key' => 'synthetic-routing-key', 'services.openrouteservice.base_url' => 'https://ors.test', 'services.openrouteservice.cache_store' => 'array', 'services.openrouteservice.ca_bundle' => null]);
    Cache::store('array')->flush();
    Http::preventStrayRequests();
});

function roadTestPoints(): array
{
    return [SupervisorRoutePlanning::COMPANY, ['latitude' => 7.155601, 'longitude' => 80.056655], ['latitude' => 7.173798, 'longitude' => 80.076749]];
}

function roadTestResponse(): array
{
    return ['features' => [['geometry' => ['type' => 'LineString', 'coordinates' => [[80.103569, 7.120398], [80.100001, 7.121001], [80.056655, 7.155601], [80.076749, 7.173798]]],
        'properties' => ['summary' => ['distance' => 12345.6, 'duration' => 1025.0]]]], 'metadata' => ['secret' => 'synthetic-routing-key']];
}

test('directions sends only ordered longitude latitude points and returns sanitized road geometry and totals', function () {
    Http::fake(['https://ors.test/v2/directions/driving-car/geojson' => Http::response(roadTestResponse())]);
    $result = app(OpenRouteServiceDirections::class)->preview(roadTestPoints());
    Http::assertSent(fn (OutgoingRequest $request): bool => $request->hasHeader('Authorization', 'synthetic-routing-key')
        && $request->hasHeader('Accept', 'application/geo+json')
        && $request->data() === ['coordinates' => [[80.103569, 7.120398], [80.056655, 7.155601], [80.076749, 7.173798]], 'instructions' => false, 'units' => 'm']);
    expect($result)->toHaveKeys(['geometry', 'distance_km', 'duration_seconds'])
        ->and($result['distance_km'])->toBe(12.346)->and($result['duration_seconds'])->toBe(1025.0)
        ->and($result['geometry']['coordinates'])->toHaveCount(4)
        ->and(json_encode($result))->not->toContain('synthetic-routing-key')->not->toContain('metadata');
});

test('cached requests avoid quota usage but reordered stops request a new ordered route', function () {
    Http::fake(['https://ors.test/v2/directions/driving-car/geojson' => Http::response(roadTestResponse())]);
    $client = app(OpenRouteServiceDirections::class);
    $client->preview(roadTestPoints());
    $client->preview(roadTestPoints());
    Http::assertSentCount(1);
    $points = roadTestPoints();
    [$points[1], $points[2]] = [$points[2], $points[1]];
    $client->preview($points);
    Http::assertSentCount(2);
    Http::assertSent(fn (OutgoingRequest $request): bool => $request['coordinates'][1] === [80.076749, 7.173798]);
});

test('provider rate limits return a bounded cooldown and do not immediately call ORS again', function () {
    Http::fake(['https://ors.test/v2/directions/driving-car/geojson' => Http::response(['error' => 'synthetic-routing-key'], 429, ['Retry-After' => '7'])]);
    foreach ([1, 2] as $attempt) {
        try {
            app(OpenRouteServiceDirections::class)->preview(roadTestPoints());
            $this->fail('Expected rate limit.');
        } catch (RoadPreviewUnavailable $exception) {
            expect($exception->status)->toBe(429)->and($exception->retryAfter)->toBeGreaterThan(0)->toBeLessThanOrEqual(7)
                ->and($exception->getMessage())->not->toContain('synthetic-routing-key');
        }
    }
    Http::assertSentCount(1);
});

test('upstream failures never return raw provider diagnostics or an invented road line', function (int $status) {
    Http::fake(['https://ors.test/v2/directions/driving-car/geojson' => Http::response(['error' => 'synthetic-routing-key'], $status)]);
    try {
        app(OpenRouteServiceDirections::class)->preview(roadTestPoints());
        $this->fail('Expected unavailable road preview.');
    } catch (RoadPreviewUnavailable $exception) {
        expect($exception->status)->toBe(502)->and($exception->getMessage())->not->toContain('synthetic-routing-key');
    }
})->with([401, 403, 400, 404, 500, 503]);

test('connection failures are sanitized without preserving the sensitive upstream exception', function () {
    Http::fake(['https://ors.test/v2/directions/driving-car/geojson' => Http::failedConnection('synthetic-routing-key')]);
    try {
        app(OpenRouteServiceDirections::class)->preview(roadTestPoints());
        $this->fail('Expected unavailable road preview.');
    } catch (RoadPreviewUnavailable $exception) {
        expect($exception->getMessage())->not->toContain('synthetic-routing-key')->and($exception->getPrevious())->toBeNull();
    }
});

test('incomplete or invalid provider geometry is rejected instead of straight line substitution', function (array $response) {
    Http::fake(['https://ors.test/v2/directions/driving-car/geojson' => Http::response($response)]);
    expect(fn () => app(OpenRouteServiceDirections::class)->preview(roadTestPoints()))->toThrow(RoadPreviewUnavailable::class);
})->with([
    'empty' => [[]],
    'no summary' => [['features' => [['geometry' => ['type' => 'LineString', 'coordinates' => [[80, 7], [80.1, 7.1]]]]]]],
    'invalid geometry' => [['features' => [['geometry' => ['type' => 'LineString', 'coordinates' => [[800, 7], [80, 7]]], 'properties' => ['summary' => ['distance' => 10, 'duration' => 3]]]]]],
    'negative distance' => [['features' => [['geometry' => ['type' => 'LineString', 'coordinates' => [[80, 7], [80.1, 7.1]]], 'properties' => ['summary' => ['distance' => -1, 'duration' => 3]]]]]],
]);

test('missing credentials and insecure base configuration do not send requests', function (?string $key, string $base) {
    config(['services.openrouteservice.key' => $key, 'services.openrouteservice.base_url' => $base]);
    expect(fn () => app(OpenRouteServiceDirections::class)->preview(roadTestPoints()))->toThrow(RoadPreviewUnavailable::class);
    Http::assertNothingSent();
})->with([[null, 'https://ors.test'], ['synthetic-key', 'http://ors.test'], ['synthetic-key', 'https://user@ors.test'], ['synthetic-key', 'https://ors.test?api_key=secret']]);

test('configured certificate bundles retain TLS verification and are passed to the HTTP client', function () {
    config(['services.openrouteservice.ca_bundle' => __FILE__]);
    Http::fake(['https://ors.test/v2/directions/driving-car/geojson' => function (OutgoingRequest $request, array $options) {
        expect($options['verify'])->toBe(__FILE__)->and($options['allow_redirects'])->toBeFalse();

        return Http::response(roadTestResponse());
    }]);
    app(OpenRouteServiceDirections::class)->preview(roadTestPoints());
    Http::assertSentCount(1);
});

test('a missing configured CA bundle fails safely before sending credentials', function () {
    config(['services.openrouteservice.ca_bundle' => __DIR__.'/missing-ca-bundle.pem']);
    expect(fn () => app(OpenRouteServiceDirections::class)->preview(roadTestPoints()))->toThrow(RoadPreviewUnavailable::class);
    Http::assertNothingSent();
});

test('anonymous and other roles cannot resolve GPS waypoints or issue provider requests', function (?string $role) {
    $request = Request::create('/', 'POST', ['worker_ids' => []]);
    $user = $role === null ? null : User::factory()->make(['role' => $role, 'email_verified_at' => null, 'password_set_at' => null]);
    $request->setUserResolver(fn () => $user);
    try {
        app(SupervisorRoutePlanning::class)->roadWaypoints($request);
        $this->fail('Expected forbidden request.');
    } catch (HttpException $exception) {
        expect($exception->getStatusCode())->toBe(403);
    }
    Http::assertNothingSent();
})->with([null, 'admin', 'manager', 'outside_worker', 'delivery_staff']);
