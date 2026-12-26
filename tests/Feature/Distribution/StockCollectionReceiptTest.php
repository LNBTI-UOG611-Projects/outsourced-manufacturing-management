<?php

use App\Distribution\CollectionWindow;
use App\Distribution\StockHandover;
use App\Distribution\TransferOperation;
use App\Manufacturing\NetTypeRates;
use App\Manufacturing\ProductionMonitoring;
use App\Manufacturing\RecordWorkerProgress;
use App\Manufacturing\StockHistory;
use App\Models\Stock;
use App\Models\User;
use App\UserRole;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/../../Support/RouteDeliveryFixtures.php';

beforeEach(function () {
    collectionClock(0);
    config(['manufacturing.stock_handover' => true, 'manufacturing.worker_progress' => true, 'manufacturing.verification' => true]);
});
afterEach(fn () => CarbonImmutable::setTestNow());

function collectionClock(int $minute): void
{
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 12:00:00', Stock::BUSINESS_TIMEZONE)->addMinutes($minute));
}

function collectionOrder(array $f, bool $historicalWeek = true, int $quantity = 4): array
{
    $service = app(StockHandover::class);
    $outcomes = array_fill_keys($f['items'], 'transferred');
    receiverVerifiedTransfer($f['supervisor']->user_id, $f['journey'], null, $f['stock']->getKey(), (string) Str::uuid(), $outcomes, null, TransferOperation::Dispatch);
    collectionClock(1);
    $visit = $service->visit($f['driver']->user_id, $f['journey'], $f['stop'], 'arrive', null)['id'];
    collectionClock(2);
    receiverVerifiedTransfer($f['driver']->user_id, $f['journey'], $visit, $f['stock']->getKey(), (string) Str::uuid(),
        array_slice($outcomes, 0, $quantity, true), null, TransferOperation::Deliver);
    if ($historicalWeek) {
        DB::table('iomdms.stocks')->where('stock_id', $f['stock']->getKey())->update(['week_start_date' => '2026-11-30']);
    }
    collectionClock(3);

    return $f + ['visit' => $visit];
}

function collectionEndpoint(array $f): string
{
    return route('driver.stock-route.collect', [$f['journey'], $f['visit']]);
}

function receiptEndpoint(array $f): string
{
    return route('supervisor.stock-dispatch.receive', $f['journey']);
}

function readHandoverSnapshot(string $id): array
{
    return json_decode(DB::table('iomdms.audit_logs')->where('entity_id', $id)->value('new_values'), true, flags: JSON_THROW_ON_ERROR);
}

test('mixed Worker collection and company receipt preserve custody and qualify only completed manufacturing', function () {
    $f = collectionOrder(routeDeliveryFixture(4), quantity: 3);
    [$completed, $incomplete, $notStarted, $unused] = $f['items'];
    $progress = app(RecordWorkerProgress::class);
    expect($progress->record($f['worker']->user_id, $completed, 5, 0))->toBeTrue();
    expect($progress->record($f['worker']->user_id, $incomplete, 2, 0))->toBeTrue();
    $source = DB::table('iomdms.stock_items')->where('stock_id', $f['stock']->getKey())->orderBy('item_id');
    $before = $source->get()->toJson();
    collectionClock(4);
    $partial = routeTransferPayload($f, [$completed => 'transferred', $incomplete => 'not_transferred'], 'Worker retained the second net for packing.');
    $driver = $this->actingAs($f['driver']);
    $driver->postJson(collectionEndpoint($f), $partial)->assertOk()->assertJson(['status' => 'partial', 'saved' => true]);
    $driver->postJson(collectionEndpoint($f), $partial)->assertOk()->assertJson(['saved' => false]);
    $driver->postJson(collectionEndpoint($f), [...$partial, 'reason' => 'Different evidence'])->assertUnprocessable();
    $this->assertDatabaseHas('iomdms.stock_handovers', [
        'handover_id' => $partial['submission_id'], 'from_user_id' => $f['worker']->user_id, 'to_user_id' => $f['driver']->user_id,
        'type' => 'worker_to_driver', 'route_stop_visit_id' => $f['visit'],
    ]);
    $this->assertDatabaseHas('iomdms.audit_logs', ['entity_id' => $partial['submission_id'], 'actor_user_id' => $f['driver']->user_id]);
    expect(readHandoverSnapshot($partial['submission_id'])['snapshots'][$completed])->toMatchArray(['classification' => 'completed_manufacturing', 'progress' => 100])
        ->and(readHandoverSnapshot($partial['submission_id'])['snapshots'][$incomplete])->toMatchArray(['classification' => 'incomplete_manufacturing', 'progress' => 40]);
    collectionClock(5);
    $fail = routeTransferPayload($f, [$notStarted => 'not_transferred'], 'The net was still in a sealed storage room.');
    $driver->postJson(collectionEndpoint($f), $fail)->assertOk()->assertJson(['status' => 'failed']);
    $driver->postJson(collectionEndpoint($f), routeTransferPayload($f, [$unused => 'transferred']))->assertUnprocessable();
    $retry = routeTransferPayload($f, [$incomplete => 'transferred', $notStarted => 'transferred']);
    $driver->postJson(collectionEndpoint($f), $retry)->assertOk()->assertJson(['status' => 'completed']);
    expect($source->get()->toJson())->toBe($before);
    collectionClock(6);
    $receipt = routeTransferPayload($f, [$completed => 'transferred', $incomplete => 'not_transferred'], 'The second net is still loaded.');
    $this->actingAs($f['supervisor'])->postJson(receiptEndpoint($f), $receipt)->assertUnprocessable();
    $driver = $this->actingAs($f['driver']);
    $driver->postJson(route('driver.stock-route.visit', [$f['journey'], $f['stop'], 'depart']), ['confirmed' => true])->assertOk();
    $driver->postJson(collectionEndpoint($f), routeTransferPayload($f, [$incomplete => 'transferred']))->assertUnprocessable();
    collectionClock(7);
    $this->actingAs($f['manager'])->postJson(receiptEndpoint($f), $receipt)->assertForbidden();
    $this->actingAs(User::factory()->create(['role' => UserRole::Admin]))->postJson(receiptEndpoint($f), $receipt)->assertForbidden();
    $this->actingAs(routeDeliveryFixture()['supervisor'])->postJson(receiptEndpoint($f), $receipt)->assertNotFound();
    $supervisor = $this->actingAs($f['supervisor']);
    $supervisor->postJson(receiptEndpoint($f), $receipt)->assertOk()->assertJson(['status' => 'partial']);
    $supervisor->postJson(receiptEndpoint($f), $receipt)->assertOk()->assertJson(['saved' => false]);
    expect(readHandoverSnapshot($receipt['submission_id'])['snapshots'][$completed]['classification'])->toBe('completed_manufacturing');
    $this->assertDatabaseHas('iomdms.stock_handovers', ['handover_id' => $receipt['submission_id'], 'type' => 'driver_to_company',
        'from_user_id' => $f['driver']->user_id, 'to_user_id' => $f['supervisor']->user_id, 'route_stop_visit_id' => null]);
    collectionClock(8);
    $supervisor->postJson(receiptEndpoint($f), routeTransferPayload($f, [$incomplete => 'not_transferred'], 'Unloading was interrupted.'))->assertOk()->assertJson(['status' => 'failed']);
    $supervisor->postJson(receiptEndpoint($f), routeTransferPayload($f, [$unused => 'transferred']))->assertUnprocessable();
    $return = routeTransferPayload($f, [$incomplete => 'transferred', $unused => 'transferred', $notStarted => 'transferred'], 'Unused stock reconciled at the depot.');
    $supervisor->postJson(receiptEndpoint($f), $return)->assertOk()->assertJson(['status' => 'completed']);
    expect(readHandoverSnapshot($return['submission_id'])['snapshots'][$unused]['classification'])->toBe('unused_stock');
    expect($source->get()->toJson())->toBe($before);
    collectionClock(9);
    $verification = fn ($item) => route('supervisor.production-items.verify', $item);
    $supervisor->postJson($verification($completed), ['confirmed' => true])->assertSuccessful();
    $supervisor->postJson($verification($incomplete), ['confirmed' => true])->assertUnprocessable();
    $supervisor->postJson($verification($unused), ['confirmed' => true])->assertUnprocessable();
    $this->assertDatabaseHas('iomdms.stock_items', ['item_id' => $completed, 'status' => 'verified', 'monthly_earning_id' => null, 'applied_unit_price' => '31.25']);
});

test('current-week collection requires Supervisor early approval and an extension prevents collection', function () {
    $f = collectionOrder(routeDeliveryFixture(1), false);
    $body = routeTransferPayload($f, [$f['items'][0] => 'transferred']);
    $window = route('supervisor.stock-dispatch.authorize-collection', $f['journey']);
    $approval = ['confirmed' => true, 'stock_id' => $f['stock']->getKey(), 'kind' => 'early', 'reason' => 'Workshop electrical repair requires early recovery.'];
    $this->actingAs($f['driver'])->postJson(collectionEndpoint($f), $body)->assertUnprocessable();
    $this->postJson($window, $approval)->assertForbidden();
    $this->actingAs($f['supervisor'])->postJson($window, [...$approval, 'kind' => 'extension', 'until' => '2026-12-18'])->assertOk();
    expect(CollectionWindow::state($f['stock']->getKey(), '2026-12-07', $f['journey'], CarbonImmutable::parse('2026-12-18 23:59', Stock::BUSINESS_TIMEZONE)))->toBe('extended')
        ->and(CollectionWindow::state($f['stock']->getKey(), '2026-12-07', $f['journey'], CarbonImmutable::parse('2026-12-19 00:00', Stock::BUSINESS_TIMEZONE)))->toBe('overdue');
    $this->actingAs($f['driver'])->postJson(collectionEndpoint($f), $body)->assertUnprocessable();
    collectionClock(4);
    $this->actingAs($f['supervisor'])->postJson($window, $approval)->assertOk();
    collectionClock(5);
    $this->actingAs($f['driver'])->postJson(collectionEndpoint($f), $body)->assertOk();
    expect(readHandoverSnapshot($body['submission_id'])['snapshots'][$f['items'][0]])->toMatchArray(['progress' => 0, 'classification' => 'incomplete_manufacturing']);
});

test('handovers fail closed after receipt evidence is missing or altered', function (string $fault) {
    $f = collectionOrder(routeDeliveryFixture(1));
    $item = $f['items'][0];
    app(RecordWorkerProgress::class)->record($f['worker']->user_id, $item, 5, 0);
    collectionClock(4);
    $body = routeTransferPayload($f, [$item => 'transferred']);
    $this->actingAs($f['driver'])->postJson(collectionEndpoint($f), $body)->assertOk();
    collectionClock(5);
    $this->postJson(route('driver.stock-route.visit', [$f['journey'], $f['stop'], 'depart']), ['confirmed' => true])->assertOk();
    collectionClock(6);
    $receipt = routeTransferPayload($f, [$item => 'transferred']);
    $this->actingAs($f['supervisor'])->postJson(receiptEndpoint($f), $receipt)->assertOk();
    $audit = DB::table('iomdms.audit_logs')->where('entity_id', $receipt['submission_id']);
    if ($fault === 'missing') {
        $audit->delete();
    } else {
        $facts = readHandoverSnapshot($receipt['submission_id']);
        $facts['snapshots'][$item]['classification'] = 'unused_stock';
        $audit->update(['new_values' => json_encode($facts, JSON_THROW_ON_ERROR)]);
    }
    collectionClock(7);
    $this->postJson(route('supervisor.production-items.verify', $item), ['confirmed' => true])->assertUnprocessable();
    $this->assertDatabaseHas('iomdms.stock_items', ['item_id' => $item, 'status' => 'completed', 'monthly_earning_id' => null]);
})->with(['missing', 'tampered']);

test('a different Driver collects and redelivers incomplete stock without reusing an earlier receipt for verification', function () {
    $f = collectionOrder(routeDeliveryFixture(2), quantity: 1);
    [$item, $unused] = $f['items'];
    $worker = $f['worker']->user_id;
    $progress = app(RecordWorkerProgress::class);
    $progress->record($worker, $item, 1, 0);
    $alternate = routeDeliveryFixture();
    DB::table('iomdms.route_assignments')->where('assign_id', $alternate['journey'])->update(['route_id' => $f['route']]);
    $driver = $alternate['driver']->user_id;
    $service = app(StockHandover::class);
    collectionClock(4);
    $visit = $service->visit($driver, $alternate['journey'], $f['stop'], 'arrive', null)['id'];
    $alternateJourney = [...$f, 'journey' => $alternate['journey'], 'visit' => $visit];
    collectionClock(5);
    $body = routeTransferPayload($f, [$item => 'transferred']);
    $this->actingAs($f['driver'])->postJson(collectionEndpoint($alternateJourney), $body)->assertNotFound();
    $this->actingAs($alternate['driver'])->postJson(collectionEndpoint($alternateJourney), $body)->assertOk();
    $blocked = fn () => expect(fn () => $progress->record($worker, $item, 2, 20))->toThrow(ValidationException::class);
    $blocked();
    collectionClock(6);
    $service->visit($driver, $alternate['journey'], $f['stop'], 'depart', null);
    $service->visit($f['driver']->user_id, $f['journey'], $f['stop'], 'depart', null);
    collectionClock(7);
    $supervisor = $this->actingAs($f['supervisor']);
    $supervisor->postJson(receiptEndpoint($f), routeTransferPayload($f, [$item => 'transferred']))->assertUnprocessable();
    $supervisor->postJson(receiptEndpoint($f), routeTransferPayload($f, [$unused => 'transferred'], 'Net was not delivered.'))->assertOk();
    $supervisor->postJson(receiptEndpoint($alternateJourney), routeTransferPayload($f, [$item => 'transferred']))->assertOk();
    app(NetTypeRates::class)->save($f['manager'], $f['net']->getKey(), [
        'unit_mfg_price' => '150.00', 'expected_unit_mfg_price' => '120.50',
    ]);
    $blocked();
    DB::table('iomdms.route_assignments')->whereIn('assign_id', [$f['journey'], $alternate['journey']])->update([
        'status' => 'completed', 'finished_at' => '2026-12-07T12:08:00+05:30',
    ]);
    $journey = DB::table('iomdms.route_assignments')->insertGetId([
        'route_id' => $f['route'], 'delivery_staff_id' => $driver, 'vehicle_id' => $alternate['vehicle'],
        'schedule_date' => '2026-12-07', 'started_at' => '2026-12-07T12:08:00+05:30', 'status' => 'in_progress',
    ], 'assign_id');
    collectionClock(9);
    $reason = 'Resume weaving with the original Worker.';
    $supervisor->postJson(route('supervisor.stock-dispatch.resume', $journey), routeTransferPayload($f, [$item => 'transferred']))->assertUnprocessable();
    $continuation = routeTransferPayload($f, [$item => 'transferred'], $reason);
    $supervisor->postJson(route('supervisor.stock-dispatch.resume', $journey), $continuation)->assertOk()->assertJson(['status' => 'pending']);
    confirmCustodyOffer($this, $continuation['submission_id'], $alternate['driver'], [$item]);
    $initial = routeTransferPayload($f, [$unused => 'transferred']);
    $this->actingAs($f['supervisor'])->postJson(route('supervisor.stock-dispatch.store', $journey), $initial)->assertOk()->assertJson(['status' => 'pending']);
    confirmCustodyOffer($this, $initial['submission_id'], $alternate['driver'], [$unused]);
    $blocked();
    collectionClock(10);
    $visit = $service->visit($driver, $journey, $f['stop'], 'arrive', null)['id'];
    collectionClock(11);
    $delivery = routeTransferPayload($f, [$item => 'transferred']);
    $this->actingAs($alternate['driver'])->postJson(route('driver.stock-route.deliver', [$journey, $visit]), $delivery)->assertOk()->assertJson(['status' => 'pending']);
    confirmCustodyOffer($this, $delivery['submission_id'], $f['worker'], [$item]);
    collectionClock(12);
    expect($progress->record($worker, $item, 5, 20))->toBeTrue();
    $verify = route('supervisor.production-items.verify', $item);
    $this->actingAs($f['supervisor'])->postJson($verify, ['confirmed' => true])->assertUnprocessable();
    collectionClock(13);
    $newRun = [...$f, 'journey' => $journey, 'visit' => $visit];
    $this->actingAs($alternate['driver'])->postJson(collectionEndpoint($newRun), routeTransferPayload($f, [$item => 'transferred']))->assertOk();
    collectionClock(14);
    $service->visit($driver, $journey, $f['stop'], 'depart', null);
    collectionClock(15);
    $this->actingAs($f['supervisor'])->postJson(receiptEndpoint($newRun), routeTransferPayload($f, [$item => 'transferred']))->assertOk();
    $timeline = app(ProductionMonitoring::class)->detail($item, $f['zone'])['transfers']['data'];
    $receipts = array_values(array_filter($timeline, fn (array $attempt) => $attempt['operation'] === 'receipt'));
    expect($receipts)->toHaveCount(2)
        ->and($receipts[0]['snapshot']['progress'])->toBe(20)
        ->and($receipts[0]['current_cycle'])->toBeFalse()
        ->and($receipts[1]['snapshot']['progress'])->toBe(100)
        ->and($receipts[1]['current_cycle'])->toBeTrue();
    collectionClock(16);
    $this->postJson($verify, ['confirmed' => true])->assertSuccessful();
    $this->assertDatabaseCount('iomdms.stock_items', 5);
    $this->assertDatabaseHas('iomdms.stock_items', ['item_id' => $item, 'status' => 'verified', 'applied_unit_price' => '31.25', 'monthly_earning_id' => null]);
    $this->assertDatabaseHas('iomdms.stock_items', ['item_id' => $unused, 'applied_unit_price' => '31.25']);
});

test('new collection and Supervisor receipt actions are gated even with an otherwise valid journey', function () {
    $f = collectionOrder(routeDeliveryFixture(1));
    $body = routeTransferPayload($f, [$f['items'][0] => 'transferred']);
    config(['manufacturing.stock_handover' => false]);
    $this->actingAs($f['driver'])->postJson(collectionEndpoint($f), $body)->assertNotFound();
    $this->actingAs($f['supervisor'])->postJson(receiptEndpoint($f), $body)->assertNotFound();
    $this->postJson(route('supervisor.stock-dispatch.resume', $f['journey']), $body)->assertNotFound();
    $this->postJson(route('supervisor.stock-dispatch.authorize-collection', $f['journey']), $body)->assertNotFound();
});

test('an undelivered continuation may be returned with its own reason and original progress', function () {
    $f = collectionOrder(routeDeliveryFixture(1));
    $item = $f['items'][0];
    app(RecordWorkerProgress::class)->record($f['worker']->user_id, $item, 3, 0);
    collectionClock(4);
    $this->actingAs($f['driver'])->postJson(collectionEndpoint($f), routeTransferPayload($f, [$item => 'transferred']))->assertOk();
    collectionClock(5);
    $service = app(StockHandover::class);
    $service->visit($f['driver']->user_id, $f['journey'], $f['stop'], 'depart', null);
    collectionClock(6);
    $this->actingAs($f['supervisor'])->postJson(receiptEndpoint($f), routeTransferPayload($f, [$item => 'transferred']))->assertOk();
    $another = routeDeliveryFixture();
    DB::table('iomdms.route_assignments')->where('assign_id', $another['journey'])->update(['route_id' => $f['route']]);
    $journey = [...$f, 'journey' => $another['journey']];
    collectionClock(7);
    $offer = routeTransferPayload($f, [$item => 'transferred'], 'Continue the net at the original workshop.');
    $this->postJson(route('supervisor.stock-dispatch.resume', $journey['journey']), $offer)->assertOk()->assertJson(['status' => 'pending']);
    confirmCustodyOffer($this, $offer['submission_id'], $another['driver'], [$item]);
    $this->actingAs($f['supervisor']);
    collectionClock(8);
    $service->visit($another['driver']->user_id, $journey['journey'], $f['stop'], 'skip', 'The workshop was closed.');
    $returned = routeTransferPayload($f, [$item => 'transferred'], 'Continuation stock was returned after the workshop closed.');
    collectionClock(9);
    $this->postJson(receiptEndpoint($journey), [...$returned, 'reason' => null])->assertUnprocessable();
    $this->postJson(receiptEndpoint($journey), $returned)->assertOk();
    expect(readHandoverSnapshot($returned['submission_id'])['snapshots'][$item])->toMatchArray([
        'classification' => 'undelivered_continuation', 'status' => 'in_progress', 'progress' => 60, 'completed_at' => null,
    ]);
    $this->assertDatabaseHas('iomdms.stock_items', ['item_id' => $item, 'status' => 'in_progress', 'progress_percent' => 60, 'applied_unit_price' => '31.25']);
    $this->postJson(route('supervisor.production-items.verify', $item), ['confirmed' => true])->assertUnprocessable();
});

test('allocated nets remain traceable through recovery, two investigations and separate verification', function () {
    $f = routeDeliveryFixture(2);
    $stock = $f['stock']->getKey();
    DB::table('iomdms.stock_items')->where('stock_id', $stock)->delete();
    stockItemGenerate($f, [['net_type_id' => $f['net']->getKey(), 'quantity' => 2]]);
    $f['items'] = DB::table('iomdms.stock_items')->where('stock_id', $stock)->orderBy('unique_net_no')->pluck('item_id')->all();
    $f = collectionOrder($f, false);
    [$finished, $unfinished] = $f['items'];
    $service = app(StockHandover::class);
    $supervisor = $f['supervisor']->user_id;
    $worker = $f['worker']->user_id;
    app(RecordWorkerProgress::class)->record($worker, $finished, 5, 0);
    app(RecordWorkerProgress::class)->record($worker, $unfinished, 2, 0);
    $report = route('supervisor.production-items.report', $finished);
    $first = ['submission_id' => (string) Str::uuid(), 'category' => 'missing_item', 'description' => 'The package listed on the manifest could not be located.'];
    $second = ['submission_id' => (string) Str::uuid(), 'category' => 'manufacturing_defect', 'description' => 'Inspect the outside cord before approval.'];
    $this->actingAs($f['supervisor'])->postJson($report, $first)->assertOk();
    $this->postJson($report, $second)->assertOk();
    $service->authorizeCollection($supervisor, $f['journey'], $stock, 'early', null, 'Transport collection for inspection.');

    collectionClock(4);
    $reason = 'Only the finished package was initially available.';
    $this->actingAs($f['driver'])->postJson(collectionEndpoint($f), routeTransferPayload($f, [$finished => 'transferred', $unfinished => 'not_transferred'], $reason))
        ->assertOk()->assertJson(['status' => 'partial']);
    collectionClock(5);
    $this->postJson(collectionEndpoint($f), routeTransferPayload($f, [$unfinished => 'transferred']))->assertOk();
    collectionClock(6);
    $service->visit($f['driver']->user_id, $f['journey'], $f['stop'], 'depart', null);
    collectionClock(7);
    $this->actingAs($f['supervisor'])->postJson(receiptEndpoint($f), routeTransferPayload($f, [$finished => 'transferred', $unfinished => 'transferred']))->assertOk();
    $verify = route('supervisor.production-items.verify', $finished);
    $this->postJson($verify, ['confirmed' => true])->assertUnprocessable()->assertJsonValidationErrors('verification');
    $resolve = fn (array $issue) => route('supervisor.production-items.resolve', [$finished, $issue['submission_id']]);
    collectionClock(8);
    $this->patchJson($resolve($first), ['resolution_note' => 'Reconciled identifier against the physical net and manifest.'])->assertOk();

    // Both discrepancy filters match during the interval with one open and one resolved issue.
    $history = app(StockHistory::class);
    foreach (['open', 'resolved'] as $status) {
        $result = $history->search($f['zone'], ['discrepancy' => $status]);
        expect($result['total'])->toBe(1)->and($result['data'][0]['item_id'])->toBe($finished);
    }
    $this->postJson($verify, ['confirmed' => true])->assertUnprocessable();
    $openFacts = app(ProductionMonitoring::class)->detail($unfinished, $f['zone']);
    $attempts = $openFacts['transfers']['data'];
    expect(array_column($attempts, 'outcome'))->toBe(['transferred', 'transferred', 'not_transferred', 'transferred', 'transferred'])
        ->and($attempts[2]['reason'])->toBe($reason)
        ->and($attempts[2]['snapshot']['progress'])->toBe(40)
        ->and($attempts[2]['actor'])->toBe($f['driver']->name)
        ->and($attempts[4]['snapshot']['classification'])->toBe('incomplete_manufacturing');

    collectionClock(9);
    $this->patchJson($resolve($second), ['resolution_note' => 'Inspection found the cord within the work order requirements.'])->assertOk();
    expect(app(ProductionMonitoring::class)->detail($finished, null)['item']['status'])->toBe('completed');
    $this->postJson($verify, ['confirmed' => true])->assertOk();
    expect(app(ProductionMonitoring::class)->detail($unfinished, null)['transfers']['data'])->toBe($attempts);
    $this->assertDatabaseCount('iomdms.monthly_earnings', 0);
    $this->assertDatabaseCount('iomdms.payments', 0);
});

test('a discrepancy resolution cannot repair contradictory physical custody', function () {
    $f = collectionOrder(routeDeliveryFixture(1));
    $item = $f['items'][0];
    app(RecordWorkerProgress::class)->record($f['worker']->user_id, $item, 5, 0);
    collectionClock(4);
    $this->actingAs($f['driver'])->postJson(collectionEndpoint($f), routeTransferPayload($f, [$item => 'transferred']))->assertOk();
    collectionClock(5);
    app(StockHandover::class)->visit($f['driver']->user_id, $f['journey'], $f['stop'], 'depart', null);
    collectionClock(6);
    $receipt = routeTransferPayload($f, [$item => 'transferred']);
    $this->actingAs($f['supervisor'])->postJson(receiptEndpoint($f), $receipt)->assertOk();
    $audit = DB::table('iomdms.audit_logs')->where('entity_id', $receipt['submission_id']);
    $audit->update(['new_values' => '"missing structured evidence"']);
    collectionClock(7);
    $issue = (string) Str::uuid();
    $this->postJson(route('supervisor.production-items.report', $item), ['submission_id' => $issue,
        'category' => 'missing_item', 'description' => 'The expected NET package requires a physical custody investigation.'])->assertOk();
    collectionClock(8);
    $this->patchJson(route('supervisor.production-items.resolve', [$item, $issue]), [
        'resolution_note' => 'Investigation is complete. The original receipt evidence is unavailable.',
    ])->assertOk();
    $this->postJson(route('supervisor.production-items.verify', $item), ['confirmed' => true])->assertUnprocessable()->assertJsonValidationErrors('verification');
    $detail = app(ProductionMonitoring::class)->detail($item, $f['zone']);
    expect($detail['custody']['state'])->toBe('needs_review')
        ->and($detail['transfers']['data'][3]['evidence'])->toBe('needs_review')
        ->and($audit->value('new_values'))->toBe('"missing structured evidence"');
});
