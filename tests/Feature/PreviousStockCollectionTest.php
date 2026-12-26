<?php

use App\Distribution\DriverHandovers;
use App\Distribution\PreviousStockCollection;
use App\Distribution\ReceiverVerification;
use App\Manufacturing\NetDiscrepancies;
use App\Manufacturing\WorkerItemCustody;
use App\Models\Stock;
use App\Models\StockItem;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;

require_once __DIR__.'/../Support/RouteDeliveryFixtures.php';

beforeEach(function () {
    $this->withoutVite();
    $this->travelTo(CarbonImmutable::parse('2026-12-14T08:00:00+05:30'));
    config(['onboarding.profile_photo_required' => false, 'business_clock.enabled' => false]);
});

function previousCollectionFixture(): array
{
    $f = routeDeliveryFixture(3);
    workerManufacturingDelivery($f, array_fill_keys($f['items'], 'transferred'));
    DB::table('iomdms.route_assignments')->where('assign_id', $f['journey'])->update(['schedule_date' => '2026-12-14', 'started_at' => '2026-12-14T07:00:00+05:30']);
    $f['visit'] = DB::table('iomdms.route_stop_visits')->insertGetId(['route_assignment_id' => $f['journey'], 'route_id' => $f['route'], 'route_stop_id' => $f['stop'], 'status' => 'arrived', 'arrived_at' => '2026-12-14T07:55:00+05:30'], 'visit_id');
    DB::table('iomdms.stock_items')->whereIn('item_id', $f['items'])->update(['status' => 'in_progress', 'progress_percent' => 60]);

    return $f;
}

function previousCollectionOffer($test, array $f, ?array $items = null): string
{
    $id = (string) Str::uuid();
    $test->actingAs($f['worker'])->post(route('worker.stock-custody.collection', [$f['journey'], $f['stock']->getKey()]),
        ['confirmed' => true, 'submission_id' => $id, 'item_ids' => $items ?? $f['items']])->assertRedirect()->assertSessionHasNoErrors();

    return $id;
}

test('Worker creates an independent previous-stock offer retaining the original stock and custody', function () {
    $f = previousCollectionFixture();
    $id = previousCollectionOffer($this, $f);
    $this->assertDatabaseHas('iomdms.stock_handovers', ['handover_id' => $id, 'stock_id' => $f['stock']->getKey(), 'route_assignment_id' => $f['journey'],
        'route_stop_visit_id' => $f['visit'], 'from_user_id' => $f['worker']->getKey(), 'to_user_id' => $f['driver']->getKey(), 'type' => 'worker_to_driver', 'status' => 'pending', 'protocol_version' => 2]);
    expect($f['stock']->fresh()->week_start_date->toDateString())->toBe('2026-12-07');
    expect(app(WorkerItemCustody::class)->states($f['worker']->getKey(), $f['stock']->getKey(), $f['items']))->each->toBe('with_worker');
    expect(app(PreviousStockCollection::class)->ready((object) ['assign_id' => $f['journey'], 'schedule_date' => '2026-12-14'], $f['worker']->getKey()))->toBeFalse();
    $this->actingAs($f['worker'])->post(route('stock-receipts.confirm', $id), ['confirmed' => true, 'received_ids' => $f['items']])->assertNotFound();
});

test('independent full partial and failed collections preserve progress and finalize every offered outcome', function (int $received) {
    $f = previousCollectionFixture();
    $id = previousCollectionOffer($this, $f);
    confirmCustodyOffer($this, $id, $f['driver'], array_slice($f['items'], 0, $received));
    $this->assertDatabaseHas('iomdms.stock_handovers', ['handover_id' => $id, 'status' => ReceiverVerification::receiptStatus(3, $received), 'receiver_confirmed_by' => $f['driver']->getKey()]);
    expect(DB::table('iomdms.stock_items')->whereIn('item_id', $f['items'])->where('progress_percent', 60)->count())->toBe(3);
    expect(DB::table('iomdms.stock_items')->whereIn('item_id', $f['items'])->where('status', 'partially_completed')->count())->toBe($received);
    $items = DB::table('iomdms.stock_items')->whereIn('item_id', $f['items'])->get();
    foreach ($items as $item) {
        $item->outside_worker_id = $f['worker']->getKey();
    }
    $states = app(WorkerItemCustody::class)->evidence($items);
    expect(count(array_filter($states, fn ($state) => $state['holderKind'] === 'driver')))->toBe($received);
    expect(count(array_filter($states, fn ($state) => $state['holderKind'] === 'worker')))->toBe(3 - $received);
    expect(app(PreviousStockCollection::class)->ready((object) ['assign_id' => $f['journey'], 'schedule_date' => '2026-12-14'], $f['worker']->getKey()))->toBeTrue();
    $this->getJson(route('stock-receipts.index'))->assertOk()->assertJsonCount(0, 'offers');
    $count = DB::table('iomdms.audit_logs')->count();
    confirmCustodyOffer($this, $id, $f['driver'], array_slice($f['items'], 0, $received));
    expect(DB::table('iomdms.audit_logs')->count())->toBe($count);
    $this->assertDatabaseMissing('iomdms.stock_items', ['status' => 'verified']);
    $this->assertDatabaseMissing('iomdms.stock_handovers', ['type' => 'driver_to_company']);
})->with([3, 2, 0]);

test('open defective NETs can be physically collected without closing the defect', function () {
    $f = previousCollectionFixture();
    $report = (string) Str::uuid();
    app(NetDiscrepancies::class)->workerReport(custodySessionRequest($f['worker']->getKey()), $f['items'][0], $report, 'Synthetic manufacturing defect remains open for inspection.');
    $id = previousCollectionOffer($this, $f);
    confirmCustodyOffer($this, $id, $f['driver'], $f['items']);
    $this->assertDatabaseHas('iomdms.stock_item_discrepancies', ['discrepancy_id' => $report, 'status' => 'open']);
    $this->assertDatabaseHas('iomdms.stock_items', ['item_id' => $f['items'][0], 'status' => 'partially_completed', 'progress_percent' => 60]);
});

test('wrong Driver cannot confirm and duplicate pending collections cannot be created', function () {
    $f = previousCollectionFixture();
    $id = previousCollectionOffer($this, $f);
    $this->actingAs($f['driver'])->post(route('worker.stock-custody.collection', [$f['journey'], $f['stock']->getKey()]), ['confirmed' => true, 'submission_id' => (string) Str::uuid(), 'item_ids' => $f['items']])->assertForbidden();
    $this->actingAs($f['worker'])->post(route('worker.stock-custody.collection', [$f['journey'], $f['stock']->getKey()]), ['confirmed' => true, 'submission_id' => (string) Str::uuid(), 'item_ids' => $f['items']])->assertSessionHasErrors('operation');
    $outsider = completedStaffTestUser('delivery_staff');
    $this->actingAs($outsider)->post(route('stock-receipts.confirm', $id), ['confirmed' => true, 'received_ids' => $f['items']])->assertNotFound();
});

test('collection requires actual arrival and the previous week without changing historical dates', function () {
    $f = previousCollectionFixture();
    DB::table('iomdms.route_stop_visits')->where('visit_id', $f['visit'])->update(['status' => 'pending', 'arrived_at' => null]);
    $this->actingAs($f['worker'])->post(route('worker.stock-custody.collection', [$f['journey'], $f['stock']->getKey()]), ['confirmed' => true, 'submission_id' => (string) Str::uuid(), 'item_ids' => $f['items']])->assertConflict();
    expect($f['stock']->fresh()->week_start_date->toDateString())->toBe('2026-12-07');
});

test('completed manufacturing and completion timestamps survive collection without verification or earnings', function () {
    $f = previousCollectionFixture();
    $completed = CarbonImmutable::now()->subMinute()->format('Y-m-d H:i:s.uP');
    DB::table('iomdms.stock_items')->whereIn('item_id', $f['items'])->update(['status' => 'completed', 'progress_percent' => 100, 'completed_at' => $completed]);
    $id = previousCollectionOffer($this, $f);
    confirmCustodyOffer($this, $id, $f['driver'], $f['items']);
    foreach ($f['items'] as $item) {
        $this->assertDatabaseHas('iomdms.stock_items', ['item_id' => $item, 'status' => 'completed', 'progress_percent' => 100, 'completed_at' => $completed, 'verified_at' => null, 'monthly_earning_id' => null]);
    }
});

test('finalized collection is immutable and different duplicate receiver outcomes are rejected', function () {
    $f = previousCollectionFixture();
    $id = previousCollectionOffer($this, $f);
    confirmCustodyOffer($this, $id, $f['driver'], array_slice($f['items'], 0, 2));
    $this->post(route('stock-receipts.confirm', $id), ['confirmed' => true, 'received_ids' => $f['items']])->assertConflict();
    expect(fn () => DB::transaction(fn () => DB::table('iomdms.stock_handovers')->where('handover_id', $id)->update(['status' => 'completed'])))->toThrow(QueryException::class);
    expect(fn () => DB::transaction(fn () => DB::table('iomdms.stock_handover_items')->where('handover_id', $id)->delete()))->toThrow(QueryException::class);
});

test('uncollected previous stock blocks readiness but a Worker without previous stock is ready', function () {
    $f = previousCollectionFixture();
    $service = app(PreviousStockCollection::class);
    expect($service->ready((object) ['assign_id' => $f['journey'], 'schedule_date' => '2026-12-14'], $f['worker']->getKey()))->toBeFalse();
    expect($service->ready((object) ['assign_id' => $f['journey'], 'schedule_date' => '2026-12-21'], $f['worker']->getKey()))->toBeTrue();
    $cards = $service->routeCards((object) ['assign_id' => $f['journey'], 'route_id' => $f['route'], 'schedule_date' => '2026-12-21', 'delivery_staff_id' => $f['driver']->getKey()]);
    expect($cards)->toHaveCount(1)->and($cards[0]['stock_id'])->toBeNull()->and($cards[0]['type_name'])->toBe('No Previous Stock to Collect');
});

test('Finish Journey cannot bypass collected NETs awaiting Company return', function () {
    $f = previousCollectionFixture();
    $id = previousCollectionOffer($this, $f);
    confirmCustodyOffer($this, $id, $f['driver'], $f['items']);
    $this->travel(1)->seconds();
    DB::table('iomdms.route_stop_visits')->where('visit_id', $f['visit'])->update(['status' => 'completed', 'departed_at' => CarbonImmutable::now()->format('Y-m-d H:i:s.uP')]);
    $this->post(route('driver.routes.finish', $f['journey']), ['confirmed' => true])->assertSessionHasErrors('operation');
    $this->assertDatabaseHas('iomdms.route_assignments', ['assign_id' => $f['journey'], 'status' => 'in_progress', 'finished_at' => null]);
    $this->assertDatabaseMissing('iomdms.stock_handovers', ['type' => 'driver_to_company']);
});

test('inspected not-manufactured material can be collected without changing its manufacturing outcome', function () {
    $f = previousCollectionFixture();
    $report = (string) Str::uuid();
    $service = app(NetDiscrepancies::class);
    $service->workerReport(custodySessionRequest($f['worker']->getKey()), $f['items'][0], $report, 'Synthetic material requires inspection before collection.');
    DB::transaction(fn () => $service->resolve($f['supervisor']->getKey(), $f['stock'], StockItem::query()->findOrFail($f['items'][0]), $report, 'Inspection confirmed this synthetic material cannot be manufactured.', 'not_manufactured'));
    $id = previousCollectionOffer($this, $f);
    confirmCustodyOffer($this, $id, $f['driver'], $f['items']);
    $this->assertDatabaseHas('iomdms.stock_items', ['item_id' => $f['items'][0], 'status' => 'not_manufactured', 'progress_percent' => 60]);
});

test('cancelled material requires a separate authorized return policy and cannot be silently collected', function () {
    $f = previousCollectionFixture();
    $report = (string) Str::uuid();
    $service = app(NetDiscrepancies::class);
    $service->workerReport(custodySessionRequest($f['worker']->getKey()), $f['items'][0], $report, 'Synthetic material requires inspection before collection.');
    DB::transaction(fn () => $service->resolve($f['supervisor']->getKey(), $f['stock'], StockItem::query()->findOrFail($f['items'][0]), $report, 'Inspection authorized cancellation of this synthetic NET.', 'cancelled'));
    $this->actingAs($f['worker'])->post(route('worker.stock-custody.collection', [$f['journey'], $f['stock']->getKey()]), ['confirmed' => true, 'submission_id' => (string) Str::uuid(), 'item_ids' => $f['items']])->assertConflict();
    expect(app(PreviousStockCollection::class)->ready((object) ['assign_id' => $f['journey'], 'schedule_date' => '2026-12-14'], $f['worker']->getKey()))->toBeFalse();
});

test('new-week delivery and previous-week collection independently gate Complete Stop and map progression', function () {
    $f = previousCollectionFixture();
    // Only disposable fixture visits are removed while preparing the not-yet-started test journey.
    DB::table('iomdms.route_stop_visits')->where('visit_id', $f['visit'])->delete();
    DB::table('iomdms.route_assignments')->where('assign_id', $f['journey'])->update(['status' => 'scheduled', 'started_at' => null]);
    DB::table('iomdms.zones')->where('zone_id', $f['zone'])->update(['delivery_day' => 1]);
    $nextWorker = completedStaffTestUser('outside_worker');
    DB::table('iomdms.outside_workers')->where('user_id', $nextWorker->getKey())->update(['zone_id' => $f['zone'], 'latitude' => 7.16, 'longitude' => 80.06]);
    $nextStop = DB::table('iomdms.route_stops')->insertGetId(['route_id' => $f['route'], 'outside_worker_id' => $nextWorker->getKey(), 'stop_sequence' => 2], 'stop_id');
    $newStock = new Stock;
    $newStock->forceFill(['outside_worker_id' => $f['worker']->getKey(), 'week_start_date' => '2026-12-14', 'net_type_id' => $f['net']->getKey(), 'planned_quantity' => 3, 'status' => 'nets_assigned'])->saveOrFail();
    $newItems = [];
    for ($i = 0; $i < 3; $i++) {
        $newItems[] = DB::table('iomdms.stock_items')->insertGetId(stockItemRow([...$f, 'stock' => $newStock], 'NEW-COLLECTION-'.Str::uuid()), 'item_id');
    }
    $companyOffer = (string) Str::uuid();
    $this->actingAs($f['supervisor'])->post(route('supervisor.stock-custody.issue', [$f['journey'], $newStock->getKey()]), ['submission_id' => $companyOffer, 'confirmed' => true, 'item_ids' => $newItems])->assertRedirect()->assertSessionHasNoErrors();
    confirmCustodyOffer($this, $companyOffer, $f['driver'], $newItems);
    $this->post(route('driver.routes.start', $f['journey']), ['confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
    $this->post(route('driver.routes.arrival', [$f['journey'], $f['stop']]), ['confirmed' => true, 'latitude' => 7.15, 'longitude' => 80.05, 'accuracy' => 10, 'captured_at' => CarbonImmutable::now()->toIso8601String()])->assertRedirect()->assertSessionHasNoErrors();
    $visit = DB::table('iomdms.route_stop_visits')->where('route_assignment_id', $f['journey'])->where('route_stop_id', $f['stop'])->value('visit_id');
    $delivery = (string) Str::uuid();
    $this->travel(1)->seconds();
    $this->post(route('driver.stock-route.deliver', [$f['journey'], $visit]), ['confirmed' => true, 'submission_id' => $delivery, 'stock_id' => $newStock->getKey(),
        'items' => array_map(fn ($id) => ['item_id' => $id, 'outcome' => 'transferred'], $newItems)])->assertRedirect()->assertSessionHasNoErrors();
    confirmCustodyOffer($this, $delivery, $f['worker'], $newItems);
    $complete = route('driver.routes.complete-stop', [$f['journey'], $f['stop']]);
    $this->actingAs($f['driver'])->post($complete, ['confirmed' => true])->assertSessionHasErrors('operation');
    $collection = previousCollectionOffer($this, $f);
    $this->actingAs($f['driver'])->post($complete, ['confirmed' => true])->assertSessionHasErrors('operation');
    confirmCustodyOffer($this, $collection, $f['driver'], array_slice($f['items'], 0, 2));
    // Exercise the read body inside the fixture transaction; production retains its read-only snapshot wrapper.
    $readRequest = custodySessionRequest($f['driver']->getKey());
    $readRequest->merge(['assignment' => $f['journey'], 'week' => 'all']);
    $data = (new ReflectionMethod(DriverHandovers::class, 'readIndex'))->invoke(app(DriverHandovers::class), $readRequest);
    $card = $data['stocks']->items()[0];
    expect($card['stock_id'])->toBe($newStock->getKey())->and($card['stopDeliveryReady'])->toBeTrue();
    $this->travel(1)->seconds();
    $this->post($complete, ['confirmed' => true])->assertRedirect(route('driver.routes.map', ['assignment' => $f['journey'], 'week' => 'all']))->assertSessionHasNoErrors();
    $this->get(route('driver.routes.map', $f['journey']))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('selectedRoute.current_stop', $nextStop)->where('stops.0.status', 'completed')->where('stops.1.status', 'pending'));
    expect($f['stock']->fresh()->week_start_date->toDateString())->toBe('2026-12-07');
    expect($newStock->fresh()->week_start_date->toDateString())->toBe('2026-12-14');
    expect(DB::table('iomdms.route_stop_visits')->where('route_assignment_id', $f['journey'])->count())->toBe(1);
    $this->assertDatabaseMissing('iomdms.route_stop_visits', ['route_assignment_id' => $f['journey'], 'route_stop_id' => $nextStop]);
});
