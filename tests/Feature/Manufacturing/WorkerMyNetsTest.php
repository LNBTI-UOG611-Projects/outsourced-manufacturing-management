<?php

use App\Manufacturing\ManufacturingVerification;
use App\Manufacturing\ProductionMonitoring;
use App\Manufacturing\RecordWorkerProgress;
use App\Models\StockItem;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/../../Support/WorkerSectionFixtures.php';

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-07T08:00:00+05:30'));
    config(['onboarding.profile_photo_required' => false, 'driver_journey.simulate_arrival' => true, 'manufacturing.worker_progress' => true, 'manufacturing.verification' => true]);
});

afterEach(fn () => $this->travelBack());

test('My NETs includes only independently received current Worker custody and excludes Company and Driver shortages', function () {
    $f = workerSectionFixture($this, 1, 2);
    $other = workerSectionFixture($this);
    $read = readWorkerNets($f);
    expect($read['nets']->total())->toBe(1)->and($read['nets']->items()[0]['item_id'])->toBe($f['items'][0])
        ->and($read['summary']['received'])->toBe(1)->and($read['summary']['planned'])->toBe(3)
        ->and($read['nets']->items()[0]['can_update'])->toBeTrue();
    $this->actingAs($other['worker'])->patchJson(route('worker.my-nets.sections', $f['items'][0]), sectionBody(['top' => 100]))->assertNotFound();
    $this->actingAs($f['worker']);
    foreach (array_slice($f['items'], 1) as $id) {
        $this->patchJson(route('worker.my-nets.sections', $id), sectionBody(['top' => 100]))->assertUnprocessable();
    }
});

test('sequential stage updates batch twenty to sixty in one save and persist after reload', function () {
    $f = workerSectionFixture($this);
    $id = $f['items'][0];
    $url = route('worker.my-nets.sections', $id);
    $this->actingAs($f['worker'])->patchJson($url, sectionBody(['top' => 100]))->assertOk()->assertJsonPath('saved', true);
    $this->assertDatabaseHas('iomdms.stock_item_sections', ['stock_item_id' => $id, 'top_percent' => 100, 'left_percent' => 0, 'revision' => 1]);
    $values = ['top' => 100, 'left' => 100, 'back' => 100, 'right' => 0, 'bottom' => 0];
    $this->patchJson($url, sectionBody($values, 1, 20))->assertOk();
    $row = collect(readWorkerNets($f)['nets']->items())->firstWhere('item_id', $id);
    expect($row['sections'])->toBe($values)->and($row['progress_percent'])->toBe(60)->and($row['revision'])->toBe(2);
    $this->assertDatabaseHas('iomdms.stock_items', ['item_id' => $id, 'progress_percent' => 60]);
    expect(fn () => app(RecordWorkerProgress::class)->recordPercent($f['worker']->getKey(), $id, 80, 60))->toThrow(ValidationException::class);
});

test('direct completion from zero records all sections atomically and preserves custody journey and earning history', function () {
    $f = workerSectionFixture($this);
    $id = $f['items'][0];
    $body = sectionBody();
    unset($body['sections']);
    $url = route('worker.my-nets.complete', $id);
    $before = DB::table('iomdms.stock_handovers')->orderBy('handover_id')->get();
    $lines = DB::table('iomdms.stock_handover_items')->orderBy('handover_id')->orderBy('stock_item_id')->get();
    $journey = DB::table('iomdms.route_assignments')->where('assign_id', $f['journey'])->first();
    $this->actingAs($f['worker'])->postJson($url, $body)->assertUnprocessable()->assertJsonValidationErrors('confirmed');
    $this->travel(1)->seconds();
    $now = CarbonImmutable::now();
    $body['confirmed'] = true;
    $this->postJson($url, $body)->assertOk()->assertJsonPath('saved', true);
    $item = StockItem::findOrFail($id);
    expect($item->status->value)->toBe('completed')->and($item->progress_percent)->toBe(100)
        ->and($item->completed_at->equalTo($now))->toBeTrue()->and($item->getRawOriginal('verified_at'))->toBeNull()->and($item->eligibleForEarnings())->toBeFalse();
    $this->assertDatabaseHas('iomdms.stock_item_sections', ['stock_item_id' => $id, 'top_percent' => 100, 'left_percent' => 100, 'back_percent' => 100, 'right_percent' => 100, 'bottom_percent' => 100]);
    $this->travel(1)->seconds();
    $this->postJson($url, $body)->assertOk()->assertJsonPath('saved', false);
    expect(StockItem::findOrFail($id)->getRawOriginal('completed_at'))->toBe($item->getRawOriginal('completed_at'))
        ->and(DB::table('iomdms.stock_handovers')->orderBy('handover_id')->get())->toEqual($before)
        ->and(DB::table('iomdms.stock_handover_items')->orderBy('handover_id')->orderBy('stock_item_id')->get())->toEqual($lines)
        ->and(DB::table('iomdms.route_assignments')->where('assign_id', $f['journey'])->first())->toEqual($journey);
    $this->assertDatabaseCount('iomdms.monthly_earnings', 0);
    expect(collect(readWorkerNets($f)['nets']->items())->firstWhere('item_id', $id)['can_update'])->toBeFalse();
    expect(collect(readWorkerNets($f)['nets']->items())->firstWhere('item_id', $id)['next_step'])->toBe('Awaiting Driver Collection');
    expect(readWorkerNets($f, ['status' => 'completed'])['nets']->total())->toBe(1);
});

test('each sequential stage advances twenty percent and the fifth requires completion confirmation', function () {
    $f = workerSectionFixture($this);
    $id = $f['items'][0];
    $url = route('worker.my-nets.sections', $id);
    $this->actingAs($f['worker']);
    $values = array_fill_keys(RecordWorkerProgress::SECTION_KEYS, 0);
    foreach (RecordWorkerProgress::SECTION_KEYS as $index => $key) {
        $values[$key] = 100;
        $body = sectionBody($values, $index, $index * 20);
        if ($index === 4) {
            $this->patchJson($url, $body)->assertUnprocessable()->assertJsonValidationErrors('confirmed');
            $body['confirmed'] = true;
        }
        $this->patchJson($url, $body)->assertOk();
        $this->assertDatabaseHas('iomdms.stock_items', ['item_id' => $id, 'progress_percent' => ($index + 1) * 20, 'status' => $index === 4 ? 'completed' : 'in_progress']);
    }
});

test('revision checks reject stale edits reused submissions and backward stages', function () {
    $f = workerSectionFixture($this);
    $id = $f['items'][0];
    $url = route('worker.my-nets.sections', $id);
    $body = sectionBody(['top' => 100]);
    $this->actingAs($f['worker'])->patchJson($url, $body)->assertOk();
    $this->patchJson($url, sectionBody(['top' => 100, 'left' => 100]))->assertUnprocessable()->assertJsonValidationErrors('progress');
    $this->patchJson($url, [...$body, 'sections' => array_replace($body['sections'], ['left' => 100])])->assertConflict();
    $this->patchJson($url, sectionBody([], 1, 20))->assertUnprocessable()->assertJsonValidationErrors('sections');
    expect(collect(readWorkerNets($f)['nets']->items())->firstWhere('item_id', $id)['sections']['top'])->toBe(100);
});

test('legacy aggregate is preserved with unknown sections and only explicit physical completion may initialize them', function () {
    $f = workerSectionFixture($this);
    $id = $f['items'][0];
    app(RecordWorkerProgress::class)->recordPercent($f['worker']->getKey(), $id, 40, 0);
    $net = collect(readWorkerNets($f)['nets']->items())->firstWhere('item_id', $id);
    expect($net['sections'])->toBeNull()->and($net['legacy_breakdown'])->toBeTrue()->and($net['can_update'])->toBeFalse()->and($net['can_complete'])->toBeTrue();
    $this->actingAs($f['worker'])->patchJson(route('worker.my-nets.sections', $id), sectionBody(['left' => 100, 'back' => 100], 0, 40))->assertUnprocessable();
    $body = sectionBody([], 0, 40);
    unset($body['sections']);
    $this->postJson(route('worker.my-nets.complete', $id), [...$body, 'confirmed' => true])->assertOk();
});

test('defect reporting blocks section updates until inspected and usable or terminal decisions restore the correct eligibility', function (string $decision) {
    $f = workerSectionFixture($this);
    $id = $f['items'][0];
    $url = route('worker.my-nets.sections', $id);
    $this->actingAs($f['worker'])->patchJson($url, sectionBody(['top' => 100, 'left' => 100, 'back' => 100]))->assertOk();
    $issue = (string) Str::uuid();
    $description = 'Torn sealed mesh prevents safe manufacturing of this NET.';
    $this->post(route('worker.net-defects.store', $id), ['submission_id' => $issue, 'description' => $description])->assertRedirect()->assertSessionHasNoErrors();
    $net = collect(readWorkerNets($f)['nets']->items())->firstWhere('item_id', $id);
    expect($net['can_update'])->toBeFalse()->and($net['problems'][0]['description'])->toBe($description)->and(readWorkerNets($f, ['status' => 'problem_reported'])['nets']->total())->toBe(1);
    expect($net['progress_percent'])->toBe(60)->and($net['next_step'])->toBe('Awaiting Supervisor Inspection')
        ->and($net['problems'][0]['reporter_name'])->toBe($f['worker']->name)->and($net['problems'][0]['reporter_role'])->toBe('outside_worker')->and($net['problems'][0]['status'])->toBe('open');
    $next = sectionBody(['top' => 100, 'left' => 100, 'back' => 100, 'right' => 100], 1, 60);
    $this->patchJson($url, $next)->assertUnprocessable();
    $this->travel(1)->seconds();
    app(ManufacturingVerification::class)->resolve($f['supervisor']->getKey(), $id, $issue, 'Inspected the physical mesh and documented this decision.', $decision);
    $net = collect(readWorkerNets($f)['nets']->items())->firstWhere('item_id', $id);
    expect($net['can_update'])->toBe($decision === 'usable');
    expect($net['progress_percent'])->toBe(60);
    if ($decision === 'usable') {
        expect($net['next_step'])->toBe('Continue Manufacturing');
        $this->patchJson($url, $next)->assertOk();
    } else {
        $this->patchJson($url, $next)->assertUnprocessable();
        expect($net['status'])->toBe($decision);
        expect(readWorkerNets($f, ['status' => $decision])['nets']->total())->toBe(1);
        $this->actingAs($f['supervisor'])->postJson(route('supervisor.production-items.verify', $id), ['confirmed' => true])->assertUnprocessable();
    }
})->with(['usable', 'not_manufactured', 'cancelled']);

test('completion labels follow independently confirmed collection and return without early verification or earnings', function () {
    $f = workerSectionFixture($this);
    $id = $f['items'][0];
    $body = sectionBody();
    unset($body['sections']);
    $this->actingAs($f['worker'])->postJson(route('worker.my-nets.complete', $id), [...$body, 'confirmed' => true])->assertOk();
    $completedAt = StockItem::findOrFail($id)->getRawOriginal('completed_at');
    $row = fn () => collect(readWorkerNets($f)['nets']->items())->firstWhere('item_id', $id);
    expect($row()['next_step'])->toBe('Awaiting Driver Collection')->and($row()['can_complete'])->toBeFalse();
    $verify = route('supervisor.production-items.verify', $id);
    $this->actingAs($f['supervisor'])->postJson($verify, ['confirmed' => true])->assertUnprocessable();
    $detail = app(ProductionMonitoring::class)->detail($id, $f['zone']);
    expect($detail['blockReason'])->toContain('Worker completion alone');
    $transport = ['driver' => $f['driver']->getKey(), 'assignment' => $f['journey'], 'visit' => DB::table('iomdms.route_stop_visits')->where('route_assignment_id', $f['journey'])->value('visit_id')];
    $this->travel(1)->seconds();
    workerManufacturingDelivery($f, [$id => 'transferred'], ['protocol_version' => 1, 'type' => 'worker_to_driver', 'from_user_id' => $f['worker']->getKey(), 'to_user_id' => $f['driver']->getKey()], $transport, now()->toIso8601String());
    expect($row()['next_step'])->toBe('In Transit to Company')->and($row()['can_update'])->toBeFalse()->and($row()['can_report'])->toBeFalse();
    $this->actingAs($f['supervisor'])->postJson($verify, ['confirmed' => true])->assertUnprocessable();
    $this->travel(1)->seconds();
    workerManufacturingDelivery($f, [$id => 'transferred'], ['protocol_version' => 1, 'type' => 'driver_to_company', 'from_user_id' => $f['driver']->getKey(), 'to_user_id' => $f['manager']->getKey(), 'route_stop_visit_id' => null], $transport, now()->toIso8601String());
    expect($row()['next_step'])->toBe('Awaiting Supervisor Verification')->and($row()['can_update'])->toBeFalse();
    $this->travel(1)->seconds();
    $this->actingAs($f['supervisor'])->postJson($verify, ['confirmed' => true])->assertOk();
    expect($row()['next_step'])->toBe('Manufacturing Verified')->and(StockItem::findOrFail($id)->getRawOriginal('completed_at'))->toBe($completedAt);
    $this->assertDatabaseCount('iomdms.monthly_earnings', 0);
});

test('delivery weeks use the safe business clock and filters affect NET rows without changing summary counts', function () {
    $f = workerSectionFixture($this);
    expect(readWorkerNets($f)['filters']['week'])->toBe('2026-12-07')->and(readWorkerNets($f, ['status' => 'not_started'])['nets']->total())->toBe(3);
    $id = $f['items'][0];
    $this->actingAs($f['worker'])->patchJson(route('worker.my-nets.sections', $id), sectionBody(['top' => 100, 'left' => 100, 'back' => 100]))->assertOk();
    $read = readWorkerNets($f, ['status' => 'in_progress']);
    expect($read['nets']->total())->toBe(1)->and($read['summary']['received'])->toBe(3)
        ->and(readWorkerNets($f, ['search' => 'does-not-exist'])['nets']->total())->toBe(0);
    config(['business_clock.enabled' => true, 'business_clock.allow_in_tests' => true, 'business_clock.datetime' => '2026-12-14 08:00:00', 'app.debug' => true]);
    expect(readWorkerNets($f)['nets']->total())->toBe(0)->and(readWorkerNets($f)['filters']['week'])->toBe('2026-12-14')
        ->and(readWorkerNets($f, ['week' => '2026-12-07'])['nets']->total())->toBe(3);
});

test('section input validation forbids malformed percentages extra front sections and injected identities', function (string $scenario) {
    $f = workerSectionFixture($this);
    $body = sectionBody();
    match ($scenario) {
        'negative' => $body['sections']['top'] = -1,
        'too large' => $body['sections']['back'] = 101,
        'fraction' => $body['sections']['bottom'] = 20.5,
        'arbitrary 15' => $body['sections']['top'] = 15,
        'arbitrary 35' => $body['sections']['top'] = 35,
        'arbitrary 75' => $body['sections']['top'] = 75,
        'first stage skipped' => $body['sections']['left'] = 100,
        'middle gap' => $body['sections'] = ['top' => 100, 'left' => 0, 'back' => 100, 'right' => 0, 'bottom' => 0],
        'missing section' => $body['sections'] = ['top' => 10],
        'front' => $body['sections']['front'] = 10,
        'worker injection' => $body['worker_id'] = $f['driver']->getKey(),
    };
    $this->actingAs($f['worker'])->patchJson(route('worker.my-nets.sections', $f['items'][0]), $body)->assertUnprocessable();
    $this->assertDatabaseCount('iomdms.stock_item_sections', 0);
    $this->assertDatabaseHas('iomdms.stock_items', ['item_id' => $f['items'][0], 'status' => 'in_progress', 'progress_percent' => 0]);
})->with(['negative', 'too large', 'fraction', 'arbitrary 15', 'arbitrary 35', 'arbitrary 75', 'first stage skipped', 'middle gap', 'missing section', 'front', 'worker injection']);

test('database rejects fractional or skipped stages independently of request validation', function (int $top, int $left) {
    $f = workerSectionFixture($this);
    expect(fn () => DB::transaction(fn () => DB::table('iomdms.stock_item_sections')->insert([
        'stock_item_id' => $f['items'][0], 'top_percent' => $top, 'left_percent' => $left,
        'back_percent' => 0, 'right_percent' => 0, 'bottom_percent' => 0, 'revision' => 1,
        'last_submission_id' => (string) Str::uuid(), 'updated_by' => $f['worker']->getKey(), 'updated_at' => now(),
    ])))->toThrow(QueryException::class);
    $this->assertDatabaseCount('iomdms.stock_item_sections', 0);
})->with([[15, 0], [0, 100]]);

test('sequential migration refuses incompatible legacy sections without converting history', function () {
    $f = workerSectionFixture($this);
    $id = $f['items'][0];
    DB::statement('ALTER TABLE iomdms.stock_item_sections DROP CONSTRAINT ck_stock_item_sections_sequential');
    DB::table('iomdms.stock_item_sections')->insert([
        'stock_item_id' => $id, 'top_percent' => 50, 'left_percent' => 0, 'back_percent' => 0,
        'right_percent' => 0, 'bottom_percent' => 0, 'revision' => 1,
        'last_submission_id' => (string) Str::uuid(), 'updated_by' => $f['worker']->getKey(), 'updated_at' => now(),
    ]);
    DB::table('iomdms.stock_items')->where('item_id', $id)->update(['progress_percent' => 10]);
    $migration = require database_path('migrations/2026_12_25_000003_enforce_sequential_net_stages.php');
    expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'requires review');
    $this->assertDatabaseHas('iomdms.stock_item_sections', ['stock_item_id' => $id, 'top_percent' => 50]);
    $this->assertDatabaseHas('iomdms.stock_items', ['item_id' => $id, 'progress_percent' => 10]);
    $net = collect(readWorkerNets($f)['nets']->items())->firstWhere('item_id', $id);
    expect($net['can_update'])->toBeFalse()->and($net['legacy_breakdown'])->toBeTrue();
});

test('section persistence enforces exact aggregation at commit and accepts the consistent saved state', function () {
    $f = workerSectionFixture($this);
    $id = $f['items'][0];
    $this->actingAs($f['worker'])->patchJson(route('worker.my-nets.sections', $id), sectionBody(['top' => 100]))->assertOk();
    DB::statement('SET CONSTRAINTS iomdms.ct_stock_item_sections_aggregate, iomdms.ct_stock_item_progress_aggregate IMMEDIATE');
    expect(fn () => DB::transaction(fn () => DB::table('iomdms.stock_items')->where('item_id', $id)->update(['progress_percent' => 40])))->toThrow(QueryException::class);
    expect(fn () => DB::transaction(fn () => DB::table('iomdms.stock_item_sections')->where('stock_item_id', $id)->delete()))->toThrow(QueryException::class);
    $this->assertDatabaseHas('iomdms.stock_items', ['item_id' => $id, 'progress_percent' => 20]);
});

test('manufacturing mutation authorization and completed verified states remain protected', function () {
    $f = workerSectionFixture($this);
    $id = $f['items'][0];
    $url = route('worker.my-nets.sections', $id);
    $this->actingAs($f['driver'])->patchJson($url, sectionBody())->assertForbidden();
    $this->actingAs($f['worker']);
    $body = sectionBody();
    unset($body['sections']);
    $this->postJson(route('worker.my-nets.complete', $id), [...$body, 'confirmed' => true])->assertOk();
    $this->patchJson($url, sectionBody([], 1, 100))->assertUnprocessable();
    $this->travel(1)->seconds();
    DB::table('iomdms.stock_items')->where('item_id', $id)->update(['status' => 'verified', 'verified_at' => CarbonImmutable::now()->toIso8601String(), 'verified_by' => $f['supervisor']->getKey()]);
    expect(collect(readWorkerNets($f, ['status' => 'verified'])['nets']->items())->firstWhere('item_id', $id)['can_update'])->toBeFalse();
    $this->patchJson($url, sectionBody([], 1, 100))->assertUnprocessable();
});
