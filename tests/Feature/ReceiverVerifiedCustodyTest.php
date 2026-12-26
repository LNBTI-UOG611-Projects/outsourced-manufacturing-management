<?php

use App\Distribution\CompanyReceiptFinalization;
use App\Distribution\DriverHandovers;
use App\Distribution\ReceiverVerification;
use App\Distribution\StockHandover;
use App\Distribution\SupervisorRoutePlanning;
use App\Distribution\SupervisorStockCustody;
use App\Distribution\TransferOperation;
use App\Http\Controllers\Manufacturing\WorkerStockCustodyController;
use App\Manufacturing\WorkerItemCustody;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

require_once __DIR__.'/../Support/RouteDeliveryFixtures.php';

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-07T08:00:00+05:30'));
    config(['onboarding.profile_photo_required' => false]);
});

afterEach(fn () => $this->travelBack());

function receiverCustodyFixture(int $quantity = 3): array
{
    $f = routeDeliveryFixture($quantity);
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
    $this->post(route('stock-receipts.confirm', $id), ['received_ids' => $f['items'], 'confirmed' => true, 'not_received_confirmed' => true, 'missing_description' => 'The listed NETs were not physically received in this synthetic handover.'])->assertForbidden();
    $this->actingAs($f['driver'])->getJson(route('stock-receipts.index'))->assertOk()->assertJsonCount(1, 'offers');
    $this->post(route('driver.routes.start', $f['journey']), ['confirmed' => true])->assertSessionHasErrors('operation');
    $this->travel(1)->seconds();
    $selected = array_slice($f['items'], 0, $received);
    $this->post(route('stock-receipts.confirm', $id), ['received_ids' => $selected, 'confirmed' => true, 'not_received_confirmed' => true, 'missing_description' => 'The listed NETs were not physically received in this synthetic handover.'])->assertRedirect();
    $this->assertDatabaseHas('iomdms.stock_handovers', ['handover_id' => $id, 'status' => $status, 'receiver_confirmed_by' => $f['driver']->getKey()]);
    expect(DB::table('iomdms.stock_handover_items')->where('handover_id', $id)->where('outcome', 'transferred')->count())->toBe($received);
    expect(DB::table('iomdms.stock_handover_items')->where('handover_id', $id)->where('missing', true)->count())->toBe(3 - $received);
    $auditCount = DB::table('iomdms.audit_logs')->count();
    $this->post(route('stock-receipts.confirm', $id), ['received_ids' => $selected, 'confirmed' => true, 'not_received_confirmed' => true, 'missing_description' => 'The listed NETs were not physically received in this synthetic handover.'])->assertRedirect();
    expect(DB::table('iomdms.audit_logs')->count())->toBe($auditCount);
    $this->assertDatabaseHas('iomdms.stocks', ['stock_id' => $f['stock']->getKey(), 'status' => 'nets_assigned']);
    expect(DB::table('iomdms.stock_items')->whereIn('item_id', $f['items'])->where('progress_percent', 0)->count())->toBe(3);
})->with([[3, 'completed'], [1, 'partial'], [0, 'failed']]);

test('pending offers cannot overlap and finalized missing NETs cannot be offered again', function () {
    $f = receiverCustodyFixture();
    $url = route('supervisor.stock-custody.issue', [$f['journey'], $f['stock']->getKey()]);
    $offer = receiverOfferPayload($f);
    $this->actingAs($f['supervisor'])->post($url, $offer)->assertRedirect();
    $this->post($url, receiverOfferPayload($f))->assertSessionHasErrors('operation');
    $this->travel(1)->seconds();
    $this->actingAs($f['driver'])->post(route('stock-receipts.confirm', $offer['submission_id']), ['received_ids' => [$f['items'][0]], 'confirmed' => true, 'not_received_confirmed' => true, 'missing_description' => 'The listed NETs were not physically received in this synthetic handover.'])->assertRedirect();
    $this->actingAs($f['supervisor'])->post($url, receiverOfferPayload($f, [$f['items'][0]]))->assertSessionHasErrors('operation');
    $retry = receiverOfferPayload($f, array_slice($f['items'], 1));
    $this->post($url, $retry)->assertSessionHasErrors('operation');
    $this->assertDatabaseMissing('iomdms.stock_handovers', ['handover_id' => $retry['submission_id']]);
});

test('Worker confirmation alone transfers delivered NETs and pending verification prevents departure', function () {
    $f = receiverCustodyFixture();
    $offer = receiverOfferPayload($f);
    expect(CompanyReceiptFinalization::outstandingRoutes([$f['journey']])[$f['journey']])->toBeTrue();
    $this->actingAs($f['supervisor'])->post(route('supervisor.stock-custody.issue', [$f['journey'], $f['stock']->getKey()]), $offer)->assertRedirect();
    $this->travel(1)->seconds();
    $this->actingAs($f['driver'])->post(route('stock-receipts.confirm', $offer['submission_id']), ['received_ids' => $f['items'], 'confirmed' => true, 'not_received_confirmed' => true, 'missing_description' => 'The listed NETs were not physically received in this synthetic handover.'])->assertRedirect();
    $this->travel(1)->seconds();
    $this->post(route('driver.routes.start', $f['journey']), ['confirmed' => true])->assertRedirect();
    expect(CarbonImmutable::parse(DB::table('iomdms.route_assignments')->where('assign_id', $f['journey'])->value('started_at'))
        ->equalTo(CarbonImmutable::now()))->toBeTrue();
    $this->travel(1)->seconds();
    $visit = $this->postJson(route('driver.stock-route.visit', [$f['journey'], $f['stop'], 'arrive']), ['confirmed' => true, 'latitude' => 7.15, 'longitude' => 80.05, 'accuracy' => 10, 'captured_at' => now()->toIso8601String()])->assertCreated()->json('id');
    $this->travel(1)->seconds();
    $payload = routeTransferPayload($f, array_fill_keys($f['items'], 'transferred'));
    $this->postJson(route('driver.stock-route.deliver', [$f['journey'], $visit]), $payload)->assertOk()->assertJson(['status' => 'pending']);
    $this->postJson(route('driver.stock-route.visit', [$f['journey'], $f['stop'], 'depart']), ['confirmed' => true])->assertUnprocessable();
    expect(app(WorkerItemCustody::class)->states($f['worker']->getKey(), $f['stock']->getKey(), $f['items']))->each->toBe('awaiting_delivery');
    $this->travel(1)->seconds();
    $this->actingAs($f['worker'])->post(route('stock-receipts.confirm', $payload['submission_id']), ['received_ids' => [$f['items'][0]], 'confirmed' => true, 'not_received_confirmed' => true, 'missing_description' => 'The listed NETs were not physically received in this synthetic handover.'])->assertRedirect();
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
    $this->assertDatabaseCount('iomdms.audit_logs', 4);
    $this->assertDatabaseCount('iomdms.stock_item_discrepancies', 2);
});

test('25 NET Company receipt finalizes full or explicitly acknowledged partial custody without a repeat request', function (int $received) {
    $f = receiverCustodyFixture(25);
    $offer = receiverOfferPayload($f);
    $this->actingAs($f['supervisor'])->post(route('supervisor.stock-custody.issue', [$f['journey'], $f['stock']->getKey()]), $offer)->assertRedirect();
    $this->travel(1)->seconds();
    $selected = array_slice($f['items'], 0, $received);
    $missing = array_slice($f['items'], $received);
    $payload = ['received_ids' => $selected, 'confirmed' => true];
    $this->actingAs($f['driver']);
    $readDriver = function (array $query = []) use ($f): array {
        $request = custodySessionRequest($f['driver']->getKey());
        $request->merge($query);

        return (new ReflectionMethod(DriverHandovers::class, 'readIndex'))->invoke(app(DriverHandovers::class), $request);
    };
    $unselected = $readDriver();
    expect($unselected['stocks']->count())->toBe(0)->and($unselected['workerOptions'])->toBe([])->and($unselected['routeReady'])->toBeFalse();
    $pendingRoute = $readDriver(['assignment' => $f['journey']]);
    expect(CompanyReceiptFinalization::outstandingRoutes([$f['journey']])[$f['journey']])->toBeTrue();
    expect($pendingRoute['routeReady'])->toBeFalse()->and($pendingRoute['stocks']->count())->toBe(1)->and($pendingRoute['workerOptions'])->toHaveCount(26);
    if ($missing !== []) {
        $this->post(route('stock-receipts.confirm', $offer['submission_id']), $payload)->assertSessionHasErrors('not_received_confirmed');
        $this->assertDatabaseHas('iomdms.stock_handovers', ['handover_id' => $offer['submission_id'], 'status' => 'pending']);
    }
    $payload['not_received_confirmed'] = $missing !== [];
    $payload['missing_description'] = 'The listed NETs were not physically received in this synthetic handover.';
    $this->post(route('stock-receipts.confirm', $offer['submission_id']), $payload)->assertRedirect();
    $this->assertDatabaseHas('iomdms.stock_handovers', ['handover_id' => $offer['submission_id'], 'status' => $missing === [] ? 'completed' : 'partial']);
    $this->getJson(route('stock-receipts.index'))->assertOk()->assertJsonCount(0, 'offers');
    $finalRoute = $readDriver(['assignment' => $f['journey'], 'search' => 'no-match']);
    expect($finalRoute['routeReady'])->toBeTrue()->and($finalRoute['stocks']->count())->toBe(0)->and($finalRoute['workerOptions'])->toHaveCount(26);
    $forged = $readDriver(['assignment' => (string) Str::uuid()]);
    expect($forged['stocks']->count())->toBe(0)->and($forged['workerOptions'])->toBe([])->and($forged['routeReady'])->toBeFalse();
    $items = DB::table('iomdms.stock_items')->whereIn('item_id', $f['items'])->get();
    foreach ($items as $item) {
        $item->outside_worker_id = $f['worker']->getKey();
    }
    $evidence = app(WorkerItemCustody::class)->evidence($items);
    expect(count(array_filter($evidence, fn ($state) => $state['holderKind'] === 'driver' && $state['holder'] === $f['driver']->getKey())))->toBe($received);
    foreach ($missing as $itemId) {
        expect($evidence[$itemId]['holderKind'])->not->toBe('driver');
    }
    foreach ($missing as $id) {
        $this->assertDatabaseHas('iomdms.stock_handover_items', ['handover_id' => $offer['submission_id'], 'stock_item_id' => $id, 'outcome' => 'not_transferred', 'missing' => true]);
    }
    $original = DB::table('iomdms.stock_handovers')->where('handover_id', $offer['submission_id'])->first();
    $originalLines = DB::table('iomdms.stock_handover_items')->where('handover_id', $offer['submission_id'])->orderBy('stock_item_id')->get()->toJson();
    $audits = DB::table('iomdms.audit_logs')->count();
    $this->post(route('stock-receipts.confirm', $offer['submission_id']), $payload)->assertRedirect();
    expect(DB::table('iomdms.audit_logs')->count())->toBe($audits);
    $changed = $payload;
    $changed['received_ids'] = [];
    $this->post(route('stock-receipts.confirm', $offer['submission_id']), $changed)->assertConflict();
    $this->actingAs($f['supervisor']);
    $this->post(route('stock-receipts.confirm', $offer['submission_id']), $payload)->assertForbidden();
    // Invoke the real read body inside the fixture's rollback-only transaction.
    // Production's outer read-only snapshot wrapper remains unchanged.
    $detail = (new ReflectionMethod(SupervisorStockCustody::class, 'readDetails'))->invoke(
        app(SupervisorStockCustody::class), custodySessionRequest($f['supervisor']->getKey()), $f['journey'], $f['stock']->getKey());
    expect($detail['stock']['custody_counts']['driver'])->toBe($received)
        ->and($detail['stock']['custody_counts']['company'])->toBe(count($missing))
        ->and($detail['stock']['custody_status'])->toBe($missing === [] ? 'With Driver' : 'Partial Receipt / Mixed Custody')
        ->and($detail['stock']['not_received_numbers'])->toHaveCount(count($missing));
    $audit = json_decode(DB::table('iomdms.audit_logs')->where('entity_id', $offer['submission_id'])->where('action', 'stock_company_to_driver')->value('new_values'), true);
    $missingNumbers = $items->whereIn('item_id', $missing)->pluck('unique_net_no')->sort()->values()->all();
    expect($audit['received_net_numbers'])->toHaveCount($received)
        ->and(collect($audit['not_received_net_numbers'])->sort()->values()->all())->toBe($missingNumbers)
        ->and(collect($detail['stock']['not_received_numbers'])->sort()->values()->all())->toBe($missingNumbers);
    expect($detail['stock']['eligible_ids'])->toBe([])
        ->and(CompanyReceiptFinalization::outstandingRoutes([$f['journey']])[$f['journey']])->toBeFalse();
    $routeRequest = custodySessionRequest($f['supervisor']->getKey());
    $routeRequest->merge(['week' => 'all']);
    $routePage = app(SupervisorRoutePlanning::class)->index($routeRequest);
    expect(collect($routePage['assignments']->items())->firstWhere('assign_id', $f['journey'])->needs_handover)->toBeFalse();
    if ($missing !== []) {
        $retry = receiverOfferPayload($f, $missing);
        $this->travel(1)->seconds();
        $this->post(route('supervisor.stock-custody.issue', [$f['journey'], $f['stock']->getKey()]), $retry)->assertSessionHasErrors('operation');
        $this->assertDatabaseMissing('iomdms.stock_handovers', ['handover_id' => $retry['submission_id']]);
        expect(DB::table('iomdms.stock_handovers')->where('handover_id', $offer['submission_id'])->first())->toEqual($original)
            ->and(DB::table('iomdms.stock_handover_items')->where('handover_id', $offer['submission_id'])->orderBy('stock_item_id')->get()->toJson())->toBe($originalLines);
        $this->actingAs($f['driver'])->getJson(route('stock-receipts.index'))->assertOk()->assertJsonCount(0, 'offers');
        expect($readDriver(['assignment' => $f['journey']])['routeReady'])->toBeTrue();
        // The legacy during-journey dispatch path must reject the same shortage too.
        $this->post(route('driver.routes.start', $f['journey']), ['confirmed' => true])->assertRedirect();
        $request = custodySessionRequest($f['supervisor']->getKey());
        try {
            app(StockHandover::class)->transfer($f['supervisor']->getKey(), $f['journey'], null, $f['stock']->getKey(), (string) Str::uuid(),
                array_fill_keys($missing, 'transferred'), null, TransferOperation::Dispatch, $request);
            $this->fail('Finalized shortages cannot be dispatched.');
        } catch (ValidationException $exception) {
            expect($exception->errors())->toHaveKey('operation');
        }
    }
})->with([25, 24]);

test('route handover remains available while another route stock needs its initial receipt', function () {
    $f = receiverCustodyFixture();
    $other = receiverCustodyFixture(1);
    DB::table('iomdms.outside_workers')->where('user_id', $other['worker']->getKey())->update(['zone_id' => $f['zone']]);
    DB::table('iomdms.route_stops')->insert(['route_id' => $f['route'], 'outside_worker_id' => $other['worker']->getKey(), 'stop_sequence' => 2]);
    $offer = receiverOfferPayload($f);
    $this->actingAs($f['supervisor'])->post(route('supervisor.stock-custody.issue', [$f['journey'], $f['stock']->getKey()]), $offer)->assertRedirect();
    confirmCustodyOffer($this, $offer['submission_id'], $f['driver'], [$f['items'][0]]);
    expect(CompanyReceiptFinalization::outstandingRoutes([$f['journey']])[$f['journey']])->toBeTrue();
    $request = custodySessionRequest($f['supervisor']->getKey());
    $request->merge(['week' => 'all']);
    $page = app(SupervisorRoutePlanning::class)->index($request);
    expect(collect($page['assignments']->items())->firstWhere('assign_id', $f['journey'])->needs_handover)->toBeTrue();
    $next = ['submission_id' => (string) Str::uuid(), 'item_ids' => $other['items'], 'confirmed' => true];
    $this->actingAs($f['supervisor'])->post(route('supervisor.stock-custody.issue', [$f['journey'], $other['stock']->getKey()]), $next)->assertRedirect();
    expect(CompanyReceiptFinalization::outstandingRoutes([$f['journey']])[$f['journey']])->toBeTrue();
    confirmCustodyOffer($this, $next['submission_id'], $f['driver'], $other['items']);
    expect(CompanyReceiptFinalization::outstandingRoutes([$f['journey']])[$f['journey']])->toBeFalse();
});

test('Driver cards separate Company receipt history from pending and finalized Worker custody', function (int $companyReceived, int $workerReceived) {
    $f = receiverCustodyFixture(25);
    $read = function () use ($f): array {
        $request = custodySessionRequest($f['driver']->getKey());
        $request->merge(['week' => 'all', 'assignment' => $f['journey']]);

        return (new ReflectionMethod(DriverHandovers::class, 'readIndex'))->invoke(app(DriverHandovers::class), $request)['stocks']->items()[0];
    };
    $company = receiverOfferPayload($f);
    $this->actingAs($f['supervisor'])->post(route('supervisor.stock-custody.issue', [$f['journey'], $f['stock']->getKey()]), $company)->assertRedirect();
    expect($read()['pendingOffers'])->toHaveCount(1)->and($read()['delivered'])->toBe(0);
    $this->travel(1)->seconds();
    $received = array_slice($f['items'], 0, $companyReceived);
    $this->actingAs($f['driver'])->post(route('stock-receipts.confirm', $company['submission_id']), ['confirmed' => true, 'received_ids' => $received, 'not_received_confirmed' => true, 'missing_description' => 'The listed NETs were not physically received in this synthetic handover.'])->assertRedirect()->assertSessionHasNoErrors();
    $card = $read();
    expect($card['withDriver'])->toBe($companyReceived)->and($card['delivered'])->toBe(0)
        ->and($card['companyNotReceived'])->toBe(25 - $companyReceived)->and($card['workerNotReceived'])->toBe(0)
        ->and($card['receiptHistory'][0]['offered'])->toBe(25)
        ->and($card['receiptHistory'][0]['confirmed_at'])->not->toBeNull()
        ->and($card['stopDeliveryReady'])->toBeFalse();
    $this->travel(1)->seconds();
    $this->post(route('driver.routes.start', $f['journey']), ['confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
    $this->travel(1)->seconds();
    $visit = $this->postJson(route('driver.stock-route.visit', [$f['journey'], $f['stop'], 'arrive']), ['confirmed' => true, 'latitude' => 7.15, 'longitude' => 80.05, 'accuracy' => 10, 'captured_at' => now()->toIso8601String()])->assertCreated()->json('id');
    if ($received !== []) {
        $this->travel(1)->seconds();
        $offer = routeTransferPayload($f, array_fill_keys($received, 'transferred'));
        $this->postJson(route('driver.stock-route.deliver', [$f['journey'], $visit]), $offer)->assertOk()->assertJson(['status' => 'pending']);
        $card = $read();
        expect($card['awaitingWorker'])->toBe($companyReceived)->and($card['withDriver'])->toBe($companyReceived)
            ->and($card['delivered'])->toBe(0)->and($card['stopDeliveryReady'])->toBeFalse();
        $this->travel(1)->seconds();
        $this->actingAs($f['worker'])->post(route('stock-receipts.confirm', $offer['submission_id']), ['confirmed' => true, 'received_ids' => array_slice($received, 0, $workerReceived), 'not_received_confirmed' => true, 'missing_description' => 'The listed NETs were not physically received in this synthetic handover.'])->assertRedirect()->assertSessionHasNoErrors();
    }
    $before = DB::table('iomdms.route_stop_visits')->where('visit_id', $visit)->first();
    $card = $read();
    expect($card['withDriver'])->toBe($companyReceived - $workerReceived)->and($card['delivered'])->toBe($workerReceived)
        ->and($card['workerNotReceived'])->toBe($companyReceived - $workerReceived)->and($card['awaitingWorker'])->toBe(0)
        ->and($card['companyNotReceived'])->toBe(25 - $companyReceived)
        ->and($card['stopDeliveryReady'])->toBe($companyReceived === $workerReceived)
        ->and(DB::table('iomdms.route_stop_visits')->where('visit_id', $visit)->first())->toEqual($before)
        ->and($before->status)->toBe('arrived')->and($before->departed_at)->toBeNull();
})->with([[25, 25], [24, 24], [25, 24], [25, 0], [0, 0]]);

test('Worker Stock Custody separates offered NETs from independently verified holdings and retains receipt history', function (int $received) {
    $f = receiverCustodyFixture();
    $read = function () use ($f): array {
        $request = custodySessionRequest($f['worker']->getKey());

        return (new ReflectionMethod(WorkerStockCustodyController::class, 'read'))->invoke(
            app(WorkerStockCustodyController::class), $request,
            app(ReceiverVerification::class), app(WorkerItemCustody::class));
    };
    $company = receiverOfferPayload($f);
    $this->actingAs($f['supervisor'])->post(route('supervisor.stock-custody.issue', [$f['journey'], $f['stock']->getKey()]), $company)->assertRedirect();
    $this->travel(1)->seconds();
    $this->actingAs($f['driver'])->post(route('stock-receipts.confirm', $company['submission_id']), ['confirmed' => true, 'received_ids' => $f['items']])->assertRedirect()->assertSessionHasNoErrors();
    expect($read()['stocks']['data'][0]['withWorker'])->toBe(0)->and($read()['stocks']['data'][0]['pendingOffers'])->toBe([]);
    expect($read()['stocks']['data'][0]['stock_id'])->toBe($f['stock']->getKey());
    $this->travel(1)->seconds();
    $this->post(route('driver.routes.start', $f['journey']), ['confirmed' => true])->assertRedirect();
    $this->travel(1)->seconds();
    $visit = $this->postJson(route('driver.stock-route.visit', [$f['journey'], $f['stop'], 'arrive']), ['confirmed' => true, 'latitude' => 7.15, 'longitude' => 80.05, 'accuracy' => 10, 'captured_at' => now()->toIso8601String()])->assertCreated()->json('id');
    $this->travel(1)->seconds();
    $offer = routeTransferPayload($f, array_fill_keys($f['items'], 'transferred'));
    $this->postJson(route('driver.stock-route.deliver', [$f['journey'], $visit]), $offer)->assertOk();
    $pending = $read();
    expect($pending['stocks']['data'][0]['withWorker'])->toBe(0)
        ->and($pending['stocks']['data'][0]['awaitingWorker'])->toBe(3)
        ->and($pending['stocks']['data'][0]['offered'])->toBe(3)
        ->and($pending['stocks']['data'][0]['pendingOffers'])->toHaveCount(1)
        ->and((int) $pending['stocks']['data'][0]['pendingOffers'][0]['offered_count'])->toBe(3)
        ->and($pending['stocks']['data'][0]['pendingOffers'][0]['sender_name'])->toBe($f['driver']->name)
        ->and($pending['stocks']['data'][0]['schedule_date'])->toBe('2026-12-07');
    $this->travel(1)->seconds();
    $body = ['confirmed' => true, 'received_ids' => array_slice($f['items'], 0, $received)];
    $this->actingAs($f['worker']);
    if ($received < 3) {
        $this->post(route('stock-receipts.confirm', $offer['submission_id']), $body)->assertSessionHasErrors('not_received_confirmed');
        $this->assertDatabaseHas('iomdms.stock_handovers', ['handover_id' => $offer['submission_id'], 'status' => 'pending']);
    }
    $body['not_received_confirmed'] = true;
    $body['missing_description'] = 'The listed NETs were not physically received in this synthetic handover.';
    $this->post(route('stock-receipts.confirm', $offer['submission_id']), $body)->assertRedirect()->assertSessionHasNoErrors();
    $confirmed = $read();
    $card = $confirmed['stocks']['data'][0];
    expect($confirmed['stocks']['total'])->toBe(1)->and($card['stock_id'])->toBe($f['stock']->getKey())
        ->and($card['pendingOffers'])->toBe([])->and($card['withWorker'])->toBe($received)
        ->and($card['awaitingWorker'])->toBe(0)->and($card['offered'])->toBe(3)->and($card['notReceived'])->toBe(3 - $received)
        ->and($card['receiptHistory'])->toHaveCount(1)
        ->and($card['receiptHistory'][0]['received'])->toHaveCount($received)
        ->and($card['receiptHistory'][0]['not_received'])->toHaveCount(3 - $received);
    $other = receiverCustodyFixture(1);
    $request = custodySessionRequest($other['worker']->getKey());
    $request->merge(['worker_id' => $f['worker']->getKey()]);
    $private = (new ReflectionMethod(WorkerStockCustodyController::class, 'read'))->invoke(
        app(WorkerStockCustodyController::class), $request,
        app(ReceiverVerification::class), app(WorkerItemCustody::class));
    expect($private['stocks']['data'][0]['withWorker'])->toBe(0)->and($private['stocks']['data'][0]['pendingOffers'])->toBe([])
        ->and($private['stocks']['data'][0]['receiptHistory'])->toBe([])->and($private['stocks']['data'][0]['stock_id'])->toBe($other['stock']->getKey());
    $this->assertDatabaseHas('iomdms.route_stop_visits', ['visit_id' => $visit, 'status' => 'arrived', 'departed_at' => null]);
})->with([3, 2, 0]);

test('Stock Custody is restricted to the Worker role', function (string $role) {
    $this->actingAs(completedStaffTestUser($role))->get(route('worker.stock-custody'))->assertForbidden();
})->with(['admin', 'manager', 'supervisor', 'delivery_staff']);

test('Worker stock weeks use owned records and the shared simulated business date without route filters', function () {
    $f = receiverCustodyFixture();
    foreach (['2026-11-30', '2026-12-14', '2026-12-21'] as $week) {
        DB::table('iomdms.stocks')->insert(['outside_worker_id' => $f['worker']->getKey(), 'week_start_date' => $week, 'planned_quantity' => 4, 'status' => 'planned', 'net_type_id' => $f['net']->getKey()]);
    }
    $other = receiverCustodyFixture(1);
    DB::table('iomdms.stocks')->where('stock_id', $other['stock']->getKey())->update(['week_start_date' => '2026-11-23']);
    config(['business_clock.read_private_file' => false, 'business_clock.enabled' => true, 'business_clock.datetime' => '2026-12-14 08:00:00', 'business_clock.allow_in_tests' => true, 'app.debug' => true]);
    $read = function (array $filters) use ($f): array {
        $request = custodySessionRequest($f['worker']->getKey());
        $request->merge($filters);

        return (new ReflectionMethod(WorkerStockCustodyController::class, 'read'))->invoke(app(WorkerStockCustodyController::class), $request, app(ReceiverVerification::class), app(WorkerItemCustody::class));
    };
    $current = $read(['week' => 'current']);
    expect($current['periods']['current']['start'])->toBe('2026-12-14')
        ->and($current['stocks']['total'])->toBe(1)->and($current['stocks']['data'][0]['delivery_week'])->toBe('2026-12-14')
        ->and($current['stocks']['data'][0]['planned_quantity'])->toBe(4)->and($current['stocks']['data'][0]['withWorker'])->toBe(0)
        ->and(array_column($current['previousWeeks'], 'start'))->toBe(['2026-12-07', '2026-11-30']);
    expect($read(['week' => 'upcoming'])['stocks']['data'][0]['delivery_week'])->toBe('2026-12-21')
        ->and($read(['week' => 'previous', 'week_start' => '2026-11-30'])['stocks']['data'][0]['delivery_week'])->toBe('2026-11-30')
        ->and($read(['week' => 'all'])['stocks']['total'])->toBe(4)
        ->and($read(['week' => 'all', 'assignment' => $other['journey']])['stocks']['total'])->toBe(4);
    expect(fn () => $read(['week' => 'previous', 'week_start' => '2026-11-23']))->toThrow(ValidationException::class);
    expect(fn () => $read(['week' => 'invalid']))->toThrow(ValidationException::class);
});
