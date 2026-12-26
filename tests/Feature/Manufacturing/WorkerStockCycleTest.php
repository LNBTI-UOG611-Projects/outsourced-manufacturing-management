<?php

use App\Distribution\ReceiverVerification;
use App\Http\Controllers\Manufacturing\WorkerStockCustodyController;
use App\Manufacturing\WorkerItemCustody;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../../Support/WorkerSectionFixtures.php';

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-07T08:00:00+05:30'));
    config(['onboarding.profile_photo_required' => false, 'driver_journey.simulate_arrival' => true, 'manufacturing.worker_progress' => true]);
});

afterEach(fn () => $this->travelBack());

function readStockCycle(array $f, array $filters = []): array
{
    $request = custodySessionRequest($f['worker']->getKey());
    $request->merge($filters);

    return (new ReflectionMethod(WorkerStockCustodyController::class, 'read'))->invoke(app(WorkerStockCustodyController::class), $request, app(ReceiverVerification::class), app(WorkerItemCustody::class));
}

function pendingCollectionFixture(array $f): string
{
    $id = (string) Str::uuid();
    DB::table('iomdms.stock_handovers')->insert([
        'handover_id' => $id, 'stock_id' => $f['stock']->getKey(), 'type' => 'worker_to_driver',
        'from_user_id' => $f['worker']->getKey(), 'to_user_id' => $f['driver']->getKey(),
        'route_assignment_id' => $f['journey'], 'route_stop_visit_id' => DB::table('iomdms.route_stop_visits')->where('route_assignment_id', $f['journey'])->value('visit_id'),
        'protocol_version' => 1, 'status' => 'pending', 'handover_date' => now(), 'offered_at' => now(),
    ]);
    DB::table('iomdms.stock_handover_items')->insert(['handover_id' => $id, 'stock_item_id' => $f['items'][0], 'verification_required' => true, 'outcome' => 'pending']);

    return $id;
}

test('one weekly card retains incoming receipt and pending outgoing collection without transferring custody', function () {
    $f = workerSectionFixture($this);
    pendingCollectionFixture($f);
    $before = [];
    foreach (['stock_items', 'stock_item_sections', 'stock_item_discrepancies', 'stock_handovers', 'stock_handover_items'] as $table) {
        $before[$table] = DB::table('iomdms.'.$table)->get()->toJson();
    }
    $read = readStockCycle($f, ['week' => 'current']);
    $card = $read['stocks']['data'][0];
    expect($read['stocks']['total'])->toBe(1)->and($card['received'])->toBe(3)->and($card['withWorker'])->toBe(3)
        ->and($card['pendingDriver'])->toBe(1)->and($card['withDriver'])->toBe(0)->and($card['collected'])->toBe(0)
        ->and($card['receiptHistory'])->toHaveCount(1)->and($card['collectionHistory'])->toHaveCount(1)
        ->and($card['collectionHistory'][0]['received'])->toBe([])->and($card['collectionHistory'][0]['pending'])->toHaveCount(1)
        ->and($card['collectionAvailable'])->toBeFalse()->and($card['manufacturing']['not_started'])->toBe(3);
    foreach ($before as $table => $json) {
        expect(DB::table('iomdms.'.$table)->get()->toJson())->toBe($json);
    }
});

test('partial collection is counted only after Driver confirmation while unreceived NETs remain Worker held', function () {
    $f = workerSectionFixture($this);
    $body = sectionBody();
    unset($body['sections']);
    $this->actingAs($f['worker'])->postJson(route('worker.my-nets.complete', $f['items'][0]), [...$body, 'confirmed' => true])->assertOk();
    $this->travel(1)->seconds();
    $visit = DB::table('iomdms.route_stop_visits')->where('route_assignment_id', $f['journey'])->value('visit_id');
    workerManufacturingDelivery($f, [$f['items'][0] => 'transferred', $f['items'][1] => 'not_transferred'], [
        'protocol_version' => 1, 'status' => 'partial', 'type' => 'worker_to_driver', 'from_user_id' => $f['worker']->getKey(), 'to_user_id' => $f['driver']->getKey(),
    ], ['driver' => $f['driver']->getKey(), 'assignment' => $f['journey'], 'visit' => $visit], now()->toIso8601String());
    $card = readStockCycle($f)['stocks']['data'][0];
    expect($card['received'])->toBe(3)->and($card['withWorker'])->toBe(2)->and($card['collected'])->toBe(1)->and($card['withDriver'])->toBe(1)
        ->and($card['collectionHistory'][0]['received'])->toHaveCount(1)->and($card['collectionHistory'][0]['not_received'])->toHaveCount(1)
        ->and($card['manufacturing']['completed'])->toBe(1)->and($card['manufacturing']['not_started'])->toBe(2);
    $this->assertDatabaseHas('iomdms.stock_items', ['item_id' => $f['items'][1], 'status' => 'in_progress', 'progress_percent' => 0]);
});

test('current collection of previous stock preserves original week and does not duplicate cards', function () {
    $f = workerSectionFixture($this);
    $f['stock']->forceFill(['week_start_date' => '2026-11-30'])->save();
    expect(readStockCycle($f, ['week' => 'current'])['stocks']['total'])->toBe(0);
    pendingCollectionFixture($f);
    $current = readStockCycle($f, ['week' => 'current']);
    expect($current['stocks']['total'])->toBe(1)->and($current['stocks']['data'][0]['delivery_week'])->toBe('2026-11-30')
        ->and($current['stocks']['data'][0]['isPreviousWeek'])->toBeTrue()->and($current['stocks']['data'][0]['pendingDriver'])->toBe(1);
    expect(readStockCycle($f, ['week' => 'previous', 'week_start' => '2026-11-30'])['stocks']['total'])->toBe(1)
        ->and(readStockCycle($f, ['week' => 'all'])['stocks']['total'])->toBe(1);
    workerManufacturingHeader($f, '2026-12-14');
    $future = readStockCycle($f, ['week' => 'upcoming'])['stocks']['data'][0];
    expect($future['delivery_week'])->toBe('2026-12-14')->and($future['received'])->toBe(0)->and($future['withWorker'])->toBe(0)->and($future['collectionAvailable'])->toBeFalse();
});

test('stock cycle ignores foreign stock filters and preserves open inspection details and manufacturing progress', function () {
    $f = workerSectionFixture($this);
    $other = workerSectionFixture($this);
    $id = $f['items'][0];
    $this->actingAs($f['worker'])->patchJson(route('worker.my-nets.sections', $id), sectionBody(['top' => 100, 'left' => 100, 'back' => 100]))->assertOk();
    $this->post(route('worker.net-defects.store', $id), ['submission_id' => (string) Str::uuid(), 'description' => 'Torn mesh requires a physical Supervisor inspection.'])->assertRedirect()->assertSessionHasNoErrors();
    $card = readStockCycle($f, ['week' => 'all', 'stock' => $other['stock']->getKey()])['stocks']['data'][0];
    expect($card['stock_id'])->toBe($f['stock']->getKey())->and($card['manufacturing']['problem_reported'])->toBe(1)
        ->and($card['openDiscrepancies'])->toHaveCount(1)->and($card['openDiscrepancies'][0]['status'])->toBe('open');
    $private = readStockCycle($other, ['stock' => $f['stock']->getKey()]);
    expect(array_column($private['stocks']['data'], 'stock_id'))->not->toContain($f['stock']->getKey());
    $this->assertDatabaseHas('iomdms.stock_items', ['item_id' => $id, 'status' => 'in_progress', 'progress_percent' => 60]);
});
