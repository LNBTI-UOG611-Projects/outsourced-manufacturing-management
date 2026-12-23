<?php

use App\Distribution\StockHandover;
use App\Distribution\TransferOperation;
use App\Manufacturing\WorkerItemCustody;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

require_once __DIR__.'/../Support/RouteDeliveryFixtures.php';

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-07T08:00:00+05:30'));
    config(['onboarding.profile_photo_required' => false]);
});

afterEach(fn () => $this->travelBack());

function receiverCustodyFixture(): array
{
    $f = routeDeliveryFixture();
    DB::table('iomdms.zones')->where('zone_id', $f['zone'])->update(['delivery_day' => 1]);
    DB::table('iomdms.outside_workers')->where('user_id', $f['worker']->getKey())->update(['latitude' => '7.150000', 'longitude' => '80.050000']);
    $f['stock']->forceFill(['status' => 'nets_assigned', 'net_type_id' => $f['net']->getKey()])->save();
    DB::table('iomdms.route_assignments')->where('assign_id', $f['journey'])->update(['status' => 'scheduled', 'started_at' => null]);

    return $f;
}

function receiverOfferPayload(array $f, ?array $ids = null): array
{
    return ['submission_id' => (string) Str::uuid(), 'item_ids' => $ids ?? $f['items'], 'confirmed' => true];
}

test('only the receiving Driver can verify full partial or missing initial NET receipts', function (int $received, string $status) {
    $f = receiverCustodyFixture();
    $payload = receiverOfferPayload($f);
    $this->actingAs($f['supervisor'])->post(route('supervisor.stock-custody.issue', [$f['journey'], $f['stock']->getKey()]), $payload)->assertRedirect();
    $id = $payload['submission_id'];
    $this->assertDatabaseHas('iomdms.stock_handovers', ['handover_id' => $id, 'status' => 'pending', 'receiver_confirmed_by' => null]);
    expect(app(WorkerItemCustody::class)->states($f['worker']->getKey(), $f['stock']->getKey(), $f['items']))->each->toBe('awaiting_delivery');
    $this->post(route('stock-receipts.confirm', $id), ['received_ids' => $f['items'], 'confirmed' => true])->assertForbidden();
    $this->actingAs($f['driver'])->getJson(route('stock-receipts.index'))->assertOk()->assertJsonCount(1, 'offers');
    $this->post(route('driver.routes.start', $f['journey']), ['confirmed' => true])->assertSessionHasErrors('operation');
    $this->travel(1)->seconds();
    $selected = array_slice($f['items'], 0, $received);
    $this->post(route('stock-receipts.confirm', $id), ['received_ids' => $selected, 'confirmed' => true])->assertRedirect();
    $this->assertDatabaseHas('iomdms.stock_handovers', ['handover_id' => $id, 'status' => $status, 'receiver_confirmed_by' => $f['driver']->getKey()]);
    expect(DB::table('iomdms.stock_handover_items')->where('handover_id', $id)->where('outcome', 'transferred')->count())->toBe($received);
    expect(DB::table('iomdms.stock_handover_items')->where('handover_id', $id)->where('missing', true)->count())->toBe(3 - $received);
    $auditCount = DB::table('iomdms.audit_logs')->count();
    $this->post(route('stock-receipts.confirm', $id), ['received_ids' => $selected, 'confirmed' => true])->assertRedirect();
    expect(DB::table('iomdms.audit_logs')->count())->toBe($auditCount);
    $this->assertDatabaseHas('iomdms.stocks', ['stock_id' => $f['stock']->getKey(), 'status' => 'nets_assigned']);
    expect(DB::table('iomdms.stock_items')->whereIn('item_id', $f['items'])->where('progress_percent', 0)->count())->toBe(3);
})->with([[3, 'completed'], [1, 'partial'], [0, 'failed']]);

test('pending offers cannot overlap and only missing NETs can be offered again', function () {
    $f = receiverCustodyFixture();
    $url = route('supervisor.stock-custody.issue', [$f['journey'], $f['stock']->getKey()]);
    $offer = receiverOfferPayload($f);
    $this->actingAs($f['supervisor'])->post($url, $offer)->assertRedirect();
    $this->post($url, receiverOfferPayload($f))->assertSessionHasErrors('operation');
    $this->travel(1)->seconds();
    $this->actingAs($f['driver'])->post(route('stock-receipts.confirm', $offer['submission_id']), ['received_ids' => [$f['items'][0]], 'confirmed' => true])->assertRedirect();
    $this->actingAs($f['supervisor'])->post($url, receiverOfferPayload($f, [$f['items'][0]]))->assertSessionHasErrors('operation');
    $retry = receiverOfferPayload($f, array_slice($f['items'], 1));
    $this->post($url, $retry)->assertRedirect();
    $this->assertDatabaseHas('iomdms.stock_handovers', ['handover_id' => $retry['submission_id'], 'status' => 'pending']);
});

test('Worker confirmation alone transfers delivered NETs and pending verification prevents departure', function () {
    $f = receiverCustodyFixture();
    $offer = receiverOfferPayload($f);
    $this->actingAs($f['supervisor'])->post(route('supervisor.stock-custody.issue', [$f['journey'], $f['stock']->getKey()]), $offer)->assertRedirect();
    $this->travel(1)->seconds();
    $this->actingAs($f['driver'])->post(route('stock-receipts.confirm', $offer['submission_id']), ['received_ids' => $f['items'], 'confirmed' => true])->assertRedirect();
    $this->travel(1)->seconds();
    $this->post(route('driver.routes.start', $f['journey']), ['confirmed' => true])->assertRedirect();
    expect(CarbonImmutable::parse(DB::table('iomdms.route_assignments')->where('assign_id', $f['journey'])->value('started_at'))
        ->equalTo(CarbonImmutable::now()))->toBeTrue();
    $this->travel(1)->seconds();
    $visit = $this->postJson(route('driver.stock-route.visit', [$f['journey'], $f['stop'], 'arrive']), ['confirmed' => true])->assertOk()->json('id');
    $this->travel(1)->seconds();
    $payload = routeTransferPayload($f, array_fill_keys($f['items'], 'transferred'));
    $this->postJson(route('driver.stock-route.deliver', [$f['journey'], $visit]), $payload)->assertOk()->assertJson(['status' => 'pending']);
    $this->postJson(route('driver.stock-route.visit', [$f['journey'], $f['stop'], 'depart']), ['confirmed' => true])->assertUnprocessable();
    expect(app(WorkerItemCustody::class)->states($f['worker']->getKey(), $f['stock']->getKey(), $f['items']))->each->toBe('awaiting_delivery');
    $this->travel(1)->seconds();
    $this->actingAs($f['worker'])->post(route('stock-receipts.confirm', $payload['submission_id']), ['received_ids' => [$f['items'][0]], 'confirmed' => true])->assertRedirect();
    $states = app(WorkerItemCustody::class)->states($f['worker']->getKey(), $f['stock']->getKey(), $f['items']);
    expect($states[$f['items'][0]])->toBe('with_worker');
    expect($states[$f['items'][1]])->toBe('awaiting_delivery');
    expect($states[$f['items'][2]])->toBe('awaiting_delivery');
    $this->assertDatabaseHas('iomdms.stock_handover_items', ['handover_id' => $payload['submission_id'], 'stock_item_id' => $f['items'][1], 'missing' => true]);
});

test('guest and unrelated receiver requests cannot inspect receipt details', function () {
    $this->getJson(route('stock-receipts.index'))->assertUnauthorized();
    $f = receiverCustodyFixture();
    $offer = receiverOfferPayload($f);
    $this->actingAs($f['supervisor'])->post(route('supervisor.stock-custody.issue', [$f['journey'], $f['stock']->getKey()]), $offer)->assertRedirect();
    $other = receiverCustodyFixture();
    $this->actingAs($other['driver'])->getJson(route('stock-receipts.show', $offer['submission_id']))->assertNotFound();
});

test('issuance rejects a different authenticated actor or a revoked original sender fingerprint', function (bool $revoked) {
    $f = receiverCustodyFixture();
    DB::table('iomdms.route_assignments')->where('assign_id', $f['journey'])->update([
        'status' => 'in_progress', 'started_at' => now()->subMinute(),
    ]);
    $request = custodySessionRequest(($revoked ? $f['supervisor'] : $f['driver'])->getKey());
    if ($revoked) {
        $f['supervisor']->forceFill(['password_hash' => 'synthetic-revoked-password-state'])->save();
    }

    try {
        app(StockHandover::class)->transfer($f['supervisor']->getKey(), $f['journey'], null,
            $f['stock']->getKey(), (string) Str::uuid(), [$f['items'][0] => 'transferred'], null, TransferOperation::Dispatch, $request);
        $this->fail('An unauthorized sender must not offer NETs.');
    } catch (HttpException $exception) {
        expect($exception->getStatusCode())->toBe(403);
    }
    $this->assertDatabaseCount('iomdms.stock_handovers', 0);
    $this->assertDatabaseCount('iomdms.stock_handover_items', 0);
    $this->assertDatabaseCount('iomdms.audit_logs', 0);
})->with([false, true]);

test('finalized receiver history cannot be edited or deleted and remains available for retries', function () {
    $f = receiverCustodyFixture();
    $offer = receiverOfferPayload($f);
    $this->actingAs($f['supervisor'])->post(route('supervisor.stock-custody.issue', [$f['journey'], $f['stock']->getKey()]), $offer)->assertRedirect();
    confirmCustodyOffer($this, $offer['submission_id'], $f['driver'], [$f['items'][0]]);
    expect(fn () => DB::transaction(fn () => DB::table('iomdms.stock_handovers')->where('handover_id', $offer['submission_id'])->delete()))
        ->toThrow(QueryException::class);
    expect(fn () => DB::transaction(fn () => DB::table('iomdms.stock_handover_items')->where('handover_id', $offer['submission_id'])
        ->update(['outcome' => 'transferred', 'missing' => false])))->toThrow(QueryException::class);
    $this->assertDatabaseHas('iomdms.stock_handovers', ['handover_id' => $offer['submission_id'], 'status' => 'partial']);
    $this->assertDatabaseHas('iomdms.stock_handover_items', ['handover_id' => $offer['submission_id'], 'stock_item_id' => $f['items'][1], 'missing' => true]);
    $this->assertDatabaseCount('iomdms.audit_logs', 2);
});
