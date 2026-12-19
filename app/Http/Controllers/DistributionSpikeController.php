<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\UserRole;
use Illuminate\Broadcasting\Broadcasters\PusherBroadcaster;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Http;
use Inertia\Inertia;
use Pusher\PusherException;

class DistributionSpikeController
{
    private const CHANNEL = 'private-spike.synthetic-journey';

    private const POINTS = [
        ['lat' => 6.9271, 'lng' => 79.8612, 'label' => 'Depot'],
        ['lat' => 6.8941, 'lng' => 79.9025, 'label' => 'Stop A'],
        ['lat' => 6.9514, 'lng' => 79.8794, 'label' => 'Stop B'],
        ['lat' => 6.9039, 'lng' => 79.9544, 'label' => 'Destination'],
    ];

    public function show(Request $request): \Inertia\Response
    {
        $browserKey = config('distribution-spike.google_enabled') ? config('distribution-spike.browser_key') : null;
        $key = config('broadcasting.connections.spike-reverb.key');

        return Inertia::render('distribution-spike', [
            'points' => self::POINTS,
            'browserKey' => $browserKey,
            'liveRoutes' => (bool) ($browserKey && config('distribution-spike.server_key') && $request->user()?->hasVerifiedEmail()),
            'reverbKey' => $key,
            'signedIn' => $request->user() !== null,
        ]);
    }

    public function manifest(): JsonResponse
    {
        return response()->json([
            'name' => 'IOMDMS Distribution Spike',
            'short_name' => 'IOMDMS Spike',
            'start_url' => route('distribution-spike.show', absolute: false).'/',
            'scope' => route('distribution-spike.show', absolute: false).'/',
            'display' => 'standalone',
            'background_color' => '#eef0f2',
            'theme_color' => '#102340',
            'icons' => array_map(fn (int $size): array => [
                'src' => route('distribution-spike.icon', ['size' => $size], absolute: false),
                'sizes' => $size.'x'.$size,
                'type' => 'image/png',
            ], [192, 512]),
        ])->header('Content-Type', 'application/manifest+json');
    }

    public function icon(string $size): Response
    {
        $png = file_get_contents(resource_path('distribution-spike/icon-'.$size.'.png'));
        abort_if($png === false, 404);

        return response($png, 200, ['Content-Type' => 'image/png']);
    }

    public function worker(): Response
    {
        return response(<<<'JS'
            self.addEventListener('install', () => self.skipWaiting());
            self.addEventListener('activate', (event) => event.waitUntil(self.clients.claim()));
            JS, 200, ['Content-Type' => 'application/javascript']);
    }

    public function sample(): JsonResponse
    {
        return response()->json(['accepted' => true, 'synthetic' => true]);
    }

    public function computeRoute(): JsonResponse
    {
        $key = config('distribution-spike.server_key');
        abort_unless(config('distribution-spike.google_enabled') && config('distribution-spike.browser_key') && is_string($key) && $key !== '', 404);
        $waypoint = fn (array $point): array => ['location' => ['latLng' => [
            'latitude' => $point['lat'],
            'longitude' => $point['lng'],
        ]]];

        try {
            $response = Http::connectTimeout(3)->timeout(12)->withoutRedirecting()->withHeaders([
                'X-Goog-Api-Key' => $key,
                'X-Goog-FieldMask' => 'routes.distanceMeters,routes.duration,routes.polyline.encodedPolyline,routes.optimizedIntermediateWaypointIndex',
            ])->post('https://routes.googleapis.com/directions/v2:computeRoutes', [
                'origin' => $waypoint(self::POINTS[0]),
                'destination' => $waypoint(self::POINTS[3]),
                'intermediates' => array_map($waypoint, array_slice(self::POINTS, 1, 2)),
                'travelMode' => 'DRIVE',
                'optimizeWaypointOrder' => true,
            ]);
        } catch (ConnectionException) {
            return response()->json(['message' => 'Routes API connection failed or timed out.'], 503);
        }

        if (! $response->successful()) {
            return response()->json(['message' => match ($response->status()) {
                429 => 'Routes API quota or rate limit reached.',
                400, 401, 403 => 'Routes API rejected the request. Check key restrictions, API access and billing.',
                default => 'Routes API is temporarily unavailable.',
            }], $response->status() === 429 ? 429 : 502);
        }

        $order = $response->json('routes.0.optimizedIntermediateWaypointIndex');
        $metres = $response->json('routes.0.distanceMeters');
        $duration = $response->json('routes.0.duration');
        $polyline = $response->json('routes.0.polyline.encodedPolyline');
        if (! in_array($order, [[0, 1], [1, 0]], true) || ! is_int($metres) || $metres < 0
            || ! is_string($duration) || ! preg_match('/^\d+(?:\.\d+)?s$/D', $duration)
            || ! is_string($polyline) || $polyline === '') {
            return response()->json(['message' => 'Routes API did not return a complete route.'], 502);
        }

        return response()->json([
            'distanceKm' => $metres / 1000,
            'durationSeconds' => (float) rtrim($duration, 's'),
            'order' => array_map(fn (int $index): int => $index + 1, $order),
            'polyline' => $polyline,
        ]);
    }

    public function authorizeChannel(Request $request): JsonResponse
    {
        $this->authorizeSyntheticJourney($request);
        $request->validate([
            'socket_id' => ['required', 'string', 'max:64', 'regex:/^\d+\.\d+$/D'],
            'channel_name' => ['required', 'in:'.self::CHANNEL],
        ]);
        $connection = Broadcast::connection('spike-reverb');
        abort_unless($connection instanceof PusherBroadcaster, 503);

        return response()->json($connection->validAuthenticationResponse($request, true));
    }

    public function publishLocation(Request $request): JsonResponse
    {
        $this->authorizeSyntheticJourney($request);
        $point = collect(self::POINTS)->random();

        try {
            Broadcast::connection('spike-reverb')->broadcast([self::CHANNEL], 'spike.location', [
                'lat' => $point['lat'],
                'lng' => $point['lng'],
                'sentAt' => (int) (microtime(true) * 1000),
            ]);
        } catch (BroadcastException|PusherException) {
            return response()->json(['message' => 'Local Reverb is unavailable.'], 503);
        }

        return response()->json(['sent' => true]);
    }

    private function authorizeSyntheticJourney(Request $request): void
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $grant = match ($user->supportedRole()) {
            UserRole::Driver => 'driver',
            UserRole::Supervisor => 'supervisor',
            UserRole::Manager => 'manager',
            default => null,
        };
        abort_unless($grant !== null && $user->getKey() === config('distribution-spike.'.$grant), 403);
        abort_unless(config('broadcasting.connections.spike-reverb.key')
            && config('broadcasting.connections.spike-reverb.secret')
            && config('broadcasting.connections.spike-reverb.app_id'), 503);
    }
}
