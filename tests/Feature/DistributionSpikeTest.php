<?php

use App\Http\Middleware\EnforceActiveAccountSession;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

test('spike is off by default and cannot be enabled in production or on a remote request', function () {
    $this->get(route('distribution-spike.show'))->assertNotFound();
    config(['distribution-spike.enabled' => true]);
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10'])->get(route('distribution-spike.manifest'))->assertNotFound();
    $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);
    $this->app->instance('env', 'production');
    $this->get(route('distribution-spike.worker'))->assertNotFound();
});

test('enabled local spike serves scoped install assets and a synthetic-only sample endpoint', function () {
    config(['distribution-spike.enabled' => true]);
    $this->get(route('distribution-spike.show'))->assertOk();
    $this->get(route('distribution-spike.manifest'))->assertOk()
        ->assertJsonPath('start_url', '/distribution-spike/')
        ->assertJsonPath('scope', '/distribution-spike/')
        ->assertJsonCount(2, 'icons');
    $this->get(route('distribution-spike.icon', ['size' => 192]))->assertOk()->assertHeader('Content-Type', 'image/png');
    $this->get(route('distribution-spike.worker'))->assertOk()->assertDontSee('caches')->assertDontSee('fetch');
    $this->postJson(route('distribution-spike.sample'))->assertExactJson(['accepted' => true, 'synthetic' => true]);
    $this->assertDatabaseCount('iomdms.location_updates', 0);
});

test('the private synthetic channel requires an active session and the correct explicit role grant', function () {
    config([
        'distribution-spike.enabled' => true,
        'broadcasting.connections.spike-reverb.app_id' => 'test-spike',
        'broadcasting.connections.spike-reverb.key' => 'test-key',
        'broadcasting.connections.spike-reverb.secret' => 'test-secret',
    ]);
    $payload = ['socket_id' => '123.456', 'channel_name' => 'private-spike.synthetic-journey'];
    $channel = route('distribution-spike.channel');
    $this->postJson($channel, $payload)->assertUnauthorized();

    foreach (['delivery_staff' => 'driver', 'supervisor' => 'supervisor', 'manager' => 'manager'] as $role => $grant) {
        $user = User::factory()->create(['role' => $role]);
        $this->actingAs($user)->postJson($channel, $payload)->assertForbidden();
        config(['distribution-spike.'.$grant => $user->getKey()]);
        $this->postJson($channel, $payload)->assertOk()->assertJsonStructure(['auth']);
    }
    foreach (['admin', 'outside_worker'] as $role) {
        $user = User::factory()->create(['role' => $role]);
        config(['distribution-spike.driver' => $user->getKey()]);
        $this->actingAs($user)->postJson($channel, $payload)->assertForbidden();
    }
    $driver = User::factory()->create(['role' => 'delivery_staff']);
    config(['distribution-spike.driver' => $driver->getKey()]);
    $this->actingAs($driver)->postJson($channel, [...$payload, 'channel_name' => 'private-other'])->assertUnprocessable();
    $this->withSession([EnforceActiveAccountSession::FINGERPRINT_KEY => 'stale'])->postJson($channel, $payload)->assertUnauthorized();
});

test('routes compute sends only server-defined waypoints and maps its response without exposing secrets', function () {
    config([
        'distribution-spike.enabled' => true,
        'distribution-spike.google_enabled' => true,
        'distribution-spike.browser_key' => 'fake-browser-key',
        'distribution-spike.server_key' => 'fake-server-key',
    ]);
    Http::fake(['routes.googleapis.com/*' => Http::response(['routes' => [[
        'optimizedIntermediateWaypointIndex' => [1, 0],
        'distanceMeters' => 23450,
        'duration' => '2902s',
        'polyline' => ['encodedPolyline' => 'synthetic-line'],
    ]]])]);
    $this->actingAs(User::factory()->create())->postJson(route('distribution-spike.routes'))
        ->assertExactJson(['distanceKm' => 23.45, 'durationSeconds' => 2902, 'order' => [2, 1], 'polyline' => 'synthetic-line']);
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('X-Goog-Api-Key', 'fake-server-key')
        && $request['optimizeWaypointOrder'] === true && count($request['intermediates']) === 2);
    $this->get(route('distribution-spike.show'))->assertDontSee('fake-server-key');
});

test('routes compute handles provider failures without reflecting the upstream response', function (int $upstream, int $expected) {
    config([
        'distribution-spike.enabled' => true,
        'distribution-spike.google_enabled' => true,
        'distribution-spike.browser_key' => 'fake-browser-key',
        'distribution-spike.server_key' => 'fake-server-key',
    ]);
    Http::fake(['routes.googleapis.com/*' => $upstream === 0
        ? Http::failedConnection()
        : Http::response(['error' => 'upstream-private-detail'], $upstream)]);
    $this->actingAs(User::factory()->create())->postJson(route('distribution-spike.routes'))
        ->assertStatus($expected)->assertDontSee('upstream-private-detail')->assertDontSee('fake-server-key');
})->with([[0, 503], [403, 502], [429, 429], [503, 502]]);
