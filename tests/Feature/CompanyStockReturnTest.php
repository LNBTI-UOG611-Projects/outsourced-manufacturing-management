<?php

use App\Distribution\CompanyStockReturn;
use App\Distribution\DriverJourneys;
use App\Distribution\SupervisorRoutePlanning;
use App\Manufacturing\NetDiscrepancies;
use App\Models\StockItem;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../Support/CompanyReturnFixtures.php';

beforeEach(function () {
    $this->withoutVite();
    $this->travelTo(CarbonImmutable::parse('2026-12-14T08:00:00+05:30'));
    config(['onboarding.profile_photo_required' => false, 'business_clock.enabled' => false, 'driver_journey.simulate_arrival' => false]);
});

test('Company returns require recorded warehouse arrival with valid fresh GPS and never fabricate it', function () {
    $f = companyReturnFixture($this);
    $url = route('driver.routes.company-return', [$f['journey'], $f['stock']->getKey()]);
    $this->post($url, ['confirmed' => true, 'submission_id' => (string) Str::uuid(), 'item_ids' => $f['items']])->assertConflict();
    $arrival = route('driver.routes.company-arrival', $f['journey']);
    $this->postJson($arrival, ['confirmed' => true])->assertUnprocessable();
    foreach ([['accuracy' => 51], ['captured_at' => CarbonImmutable::now()->subSeconds(61)->toIso8601String()], ['latitude' => 8.0]] as $invalid) {
        $this->postJson($arrival, array_replace(companyArrivalPayload(), $invalid))->assertUnprocessable();
    }
    $this->post(route('driver.routes.simulate-company-arrival', $f['journey']), ['confirmed' => true])->assertForbidden();
    $this->assertDatabaseMissing('iomdms.audit_logs', ['entity_id' => $f['journey'], 'action' => 'journey.company_arrived']);
    $this->post($arrival, companyArrivalPayload())->assertRedirect()->assertSessionHasNoErrors();
    $this->post($arrival, companyArrivalPayload())->assertRedirect()->assertSessionHasNoErrors();
    expect(DB::table('iomdms.audit_logs')->where('entity_id', $f['journey'])->where('action', 'journey.company_arrived')->count())->toBe(1);
});

test('Driver offers original previous-week stock and pending Company returns retain Driver custody', function () {
    $f = companyReturnFixture($this);
    $id = offerCompanyReturn($this, $f);
    $this->assertDatabaseHas('iomdms.stock_handovers', ['handover_id' => $id, 'stock_id' => $f['stock']->getKey(), 'type' => 'driver_to_company', 'protocol_version' => 3, 'status' => 'pending',
        'from_user_id' => $f['driver']->getKey(), 'to_user_id' => $f['supervisor']->getKey(), 'route_stop_visit_id' => null, 'receiver_confirmed_at' => null]);
    $assignment = DB::table('iomdms.route_assignments')->where('assign_id', $f['journey'])->first();
    $data = app(CompanyStockReturn::class)->read($assignment);
    expect($data['totals']['with_driver'])->toBe(3)->and($data['totals']['pending'])->toBe(3)->and($data['totals']['received'])->toBe(0)->and($data['settled'])->toBeFalse();
    expect($f['stock']->fresh()->week_start_date->toDateString())->toBe('2026-12-07');
    $this->post(route('driver.routes.finish', $f['journey']), ['confirmed' => true])->assertSessionHasErrors('operation');
    $this->post(route('driver.routes.company-return', [$f['journey'], $f['stock']->getKey()]), ['confirmed' => true, 'submission_id' => (string) Str::uuid(), 'item_ids' => $f['items']])->assertSessionHasErrors('operation');
    $this->actingAs($f['supervisor'])->getJson(route('stock-receipts.index'))->assertOk()->assertJsonCount(1, 'offers')->assertJsonPath('offers.0.stock_week', '2026-12-07');
});

test('independent full partial and failed Company receipts preserve manufacturing and exact missing responsibility', function (int $received) {
    $f = companyReturnFixture($this);
    $id = offerCompanyReturn($this, $f);
    confirmCustodyOffer($this, $id, $f['supervisor'], array_slice($f['items'], 0, $received));
    $assignment = DB::table('iomdms.route_assignments')->where('assign_id', $f['journey'])->first();
    $data = app(CompanyStockReturn::class)->read($assignment);
    expect($data['totals']['received'])->toBe($received)->and($data['totals']['with_driver'])->toBe(3 - $received)
        ->and($data['totals']['not_received'])->toBe(3 - $received)->and($data['totals']['pending'])->toBe(0)->and($data['settled'])->toBe($received === 3);
    expect(DB::table('iomdms.stock_items')->whereIn('item_id', $f['items'])->where('status', 'partially_completed')->where('progress_percent', 60)->whereNull('verified_at')->whereNull('monthly_earning_id')->count())->toBe(3);
    expect(DB::table('iomdms.stock_item_discrepancies')->where('originating_handover_id', $id)->where('category', 'missing_item')->where('status', 'open')->where('reported_by', $f['supervisor']->getKey())->count())->toBe(3 - $received);
    $this->getJson(route('stock-receipts.index'))->assertJsonCount(0, 'offers');
    $count = DB::table('iomdms.audit_logs')->count();
    confirmCustodyOffer($this, $id, $f['supervisor'], array_slice($f['items'], 0, $received));
    expect(DB::table('iomdms.audit_logs')->count())->toBe($count);
    expect(fn () => DB::transaction(fn () => DB::table('iomdms.stock_handovers')->where('handover_id', $id)->delete()))->toThrow(QueryException::class);
    $this->actingAs($f['driver']);
    $response = $this->post(route('driver.routes.finish', $f['journey']), ['confirmed' => true]);
    if ($received === 3) {
        $response->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('iomdms.route_assignments', ['assign_id' => $f['journey'], 'status' => 'completed']);
        $this->assertDatabaseHas('iomdms.routes', ['route_id' => $f['route'], 'status' => 'approved']);
        expect($assignment->started_at)->toBe(DB::table('iomdms.route_assignments')->where('assign_id', $f['journey'])->value('started_at'));
        $points = app(DriverJourneys::class)->directionPoints(custodySessionRequest($f['driver']->getKey()), $f['journey']);
        expect($points)->toHaveCount(3)->and($points[array_key_last($points)])->toBe(SupervisorRoutePlanning::COMPANY);
    } else {
        $response->assertSessionHasErrors('operation');
        $this->assertDatabaseHas('iomdms.route_assignments', ['assign_id' => $f['journey'], 'status' => 'in_progress', 'finished_at' => null]);
    }
})->with([3, 2, 0]);

test('Worker Driver and unauthorized Supervisors cannot confirm Company returns', function () {
    $f = companyReturnFixture($this);
    $id = offerCompanyReturn($this, $f);
    foreach ([$f['worker'], $f['driver'], completedStaffTestUser('supervisor')] as $outsider) {
        $this->actingAs($outsider)->post(route('stock-receipts.confirm', $id), ['confirmed' => true, 'received_ids' => $f['items']])->assertNotFound();
    }
    $this->actingAs($f['supervisor'])->post(route('stock-receipts.confirm', $id), ['confirmed' => true, 'received_ids' => []])->assertSessionHasErrors('not_received_confirmed');
});

test('only collected Driver-held NETs can be returned and Company-held NETs cannot be reoffered', function () {
    $f = companyReturnFixture($this);
    $id = offerCompanyReturn($this, $f);
    confirmCustodyOffer($this, $id, $f['supervisor'], $f['items']);
    $this->actingAs($f['driver'])->post(route('driver.routes.company-return', [$f['journey'], $f['stock']->getKey()]), ['confirmed' => true, 'submission_id' => (string) Str::uuid(), 'item_ids' => $f['items']])->assertConflict();
    $this->post(route('driver.routes.company-return', [$f['journey'], $f['new_stock']->getKey()]), ['confirmed' => true, 'submission_id' => (string) Str::uuid(), 'item_ids' => $f['new_items']])->assertConflict();
});

test('a resolved Company shortage permits a separate corrective offer without altering the finalized partial receipt', function () {
    $f = companyReturnFixture($this);
    $id = offerCompanyReturn($this, $f);
    confirmCustodyOffer($this, $id, $f['supervisor'], array_slice($f['items'], 0, 2));
    $missing = $f['items'][2];
    $this->actingAs($f['driver'])->post(route('driver.routes.company-return', [$f['journey'], $f['stock']->getKey()]), ['confirmed' => true, 'submission_id' => (string) Str::uuid(), 'item_ids' => [$missing]])->assertConflict();
    $discrepancy = DB::table('iomdms.stock_item_discrepancies')->where('originating_handover_id', $id)->where('stock_item_id', $missing)->value('discrepancy_id');
    DB::transaction(fn () => app(NetDiscrepancies::class)->resolve($f['supervisor']->getKey(), $f['stock'], StockItem::query()->findOrFail($missing), $discrepancy, 'Inspection located the original NET for a separate corrective physical return.', 'resolved_without_change'));
    $correction = offerCompanyReturn($this, $f, [$missing]);
    confirmCustodyOffer($this, $correction, $f['supervisor'], [$missing]);
    $this->assertDatabaseHas('iomdms.stock_handovers', ['handover_id' => $id, 'status' => 'partial']);
    $this->assertDatabaseHas('iomdms.stock_handover_items', ['handover_id' => $id, 'stock_item_id' => $missing, 'outcome' => 'not_transferred', 'missing' => true]);
    $assignment = DB::table('iomdms.route_assignments')->where('assign_id', $f['journey'])->first();
    expect(app(CompanyStockReturn::class)->read($assignment)['settled'])->toBeTrue();
});

test('warehouse arrival is forbidden before Worker stops complete and wrong Drivers cannot create return offers', function () {
    $f = companyReturnFixture($this);
    DB::table('iomdms.route_stop_visits')->where('visit_id', $f['visit'])->update(['status' => 'arrived', 'departed_at' => null]);
    $this->post(route('driver.routes.company-arrival', $f['journey']), companyArrivalPayload())->assertConflict();
    $outsider = completedStaffTestUser('delivery_staff');
    $this->actingAs($outsider)->post(route('driver.routes.company-arrival', $f['journey']), companyArrivalPayload())->assertNotFound();
    $this->post(route('driver.routes.company-return', [$f['journey'], $f['stock']->getKey()]), ['confirmed' => true, 'submission_id' => (string) Str::uuid(), 'item_ids' => $f['items']])->assertNotFound();
});

test('completed manufacturing and open defects survive physical Company receipt unchanged', function (bool $completed, bool $defect) {
    $f = companyReturnFixture($this, completed: $completed, defect: $defect);
    $before = DB::table('iomdms.stock_items')->whereIn('item_id', $f['items'])->orderBy('item_id')->get()->toJson();
    $id = offerCompanyReturn($this, $f);
    confirmCustodyOffer($this, $id, $f['supervisor'], $f['items']);
    expect(DB::table('iomdms.stock_items')->whereIn('item_id', $f['items'])->orderBy('item_id')->get()->toJson())->toBe($before);
    if ($defect) {
        $this->assertDatabaseHas('iomdms.stock_item_discrepancies', ['discrepancy_id' => $f['defect'], 'status' => 'open']);
    }
    $this->assertDatabaseCount('iomdms.monthly_earnings', 0);
})->with([[true, false], [false, true]]);

test('local simulated Company arrival is explicit and records no GPS telemetry', function () {
    $f = companyReturnFixture($this);
    config(['driver_journey.simulate_arrival' => true]);
    $before = DB::table('iomdms.location_updates')->count();
    $this->post(route('driver.routes.simulate-company-arrival', $f['journey']), ['confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
    $facts = json_decode(DB::table('iomdms.audit_logs')->where('entity_id', $f['journey'])->where('action', 'journey.company_arrived')->value('new_values'), true);
    expect($facts['mode'])->toBe('local_simulation')->and($facts['accuracy_m'])->toBeNull()->and($facts['captured_at'])->toBeNull();
    expect(DB::table('iomdms.location_updates')->count())->toBe($before);
});

test('Company-return offers replay safely and finalized item results cannot be changed', function () {
    $f = companyReturnFixture($this);
    $id = offerCompanyReturn($this, $f);
    $count = DB::table('iomdms.audit_logs')->count();
    $this->post(route('driver.routes.company-return', [$f['journey'], $f['stock']->getKey()]), ['confirmed' => true, 'submission_id' => $id, 'item_ids' => $f['items']])->assertRedirect()->assertSessionHasNoErrors();
    expect(DB::table('iomdms.audit_logs')->count())->toBe($count);
    confirmCustodyOffer($this, $id, $f['supervisor'], $f['items']);
    expect(fn () => DB::transaction(fn () => DB::table('iomdms.stock_handover_items')->where('handover_id', $id)->update(['missing' => true])))->toThrow(QueryException::class);
    $this->post(route('stock-receipts.confirm', $id), ['confirmed' => true, 'received_ids' => []])->assertConflict();
});

test('Finish Journey uses real completion time when the private business clock is simulated', function () {
    $f = companyReturnFixture($this);
    $this->travelTo(CarbonImmutable::parse('2026-12-26T11:00:00+05:30'));
    config(['business_clock.enabled' => true, 'business_clock.allow_in_tests' => true, 'business_clock.read_private_file' => false,
        'business_clock.datetime' => '2026-12-14 08:00:00', 'app.debug' => true]);
    $id = offerCompanyReturn($this, $f);
    confirmCustodyOffer($this, $id, $f['supervisor'], $f['items']);
    $this->actingAs($f['driver'])->post(route('driver.routes.finish', $f['journey']), ['confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
    $finished = DB::table('iomdms.route_assignments')->where('assign_id', $f['journey'])->value('finished_at');
    expect(CarbonImmutable::parse($finished)->equalTo(CarbonImmutable::now()))->toBeTrue();
    expect(CarbonImmutable::parse($finished)->setTimezone('Asia/Colombo')->toDateString())->toBe('2026-12-26');
});

test('collection and Company return migrations upgrade predecessor guards without changing existing records', function () {
    $before = DB::table('iomdms.stock_items')->orderBy('item_id')->get()->toJson();
    // Rehearse the predecessor definitions inside the isolated test rollback.
    DB::statement('ALTER TABLE iomdms.stock_handovers DROP CONSTRAINT ck_company_return_receiver, DROP CONSTRAINT ck_worker_collection_receiver, DROP CONSTRAINT ck_stock_handovers_protocol');
    DB::statement('ALTER TABLE iomdms.stock_handovers ADD CONSTRAINT ck_stock_handovers_protocol CHECK (protocol_version IN (0,1))');
    foreach ([
        'guard_receiver_handover' => '2026_12_23_034059_add_receiver_verification_to_stock_handovers.php',
        'guard_receiver_handover_item' => '2026_12_23_034059_add_receiver_verification_to_stock_handovers.php',
        'guard_net_discrepancy_history' => '2026_12_25_000001_extend_net_discrepancy_provenance.php',
        'guard_net_terminal_status' => '2026_12_25_000001_extend_net_discrepancy_provenance.php',
    ] as $function => $file) {
        $source = file_get_contents(database_path('migrations/'.$file));
        expect($source)->toBeString();
        $pattern = '/CREATE FUNCTION iomdms\.'.preg_quote($function, '/').'\(\) RETURNS trigger LANGUAGE plpgsql AS \$\$(.*?)\$\$;/s';
        expect(preg_match($pattern, $source, $matches))->toBe(1);
        $definition = str_replace('CREATE FUNCTION', 'CREATE OR REPLACE FUNCTION', $matches[0]);
        expect(DB::connection()->getPdo()->exec($definition))->not->toBeFalse();
    }
    (require database_path('migrations/2026_12_26_000000_protect_receiver_verified_worker_collections.php'))->up();
    (require database_path('migrations/2026_12_26_000001_protect_receiver_verified_company_returns.php'))->up();
    expect(DB::table('iomdms.stock_items')->orderBy('item_id')->get()->toJson())->toBe($before);
    foreach (['ck_worker_collection_receiver', 'ck_company_return_receiver'] as $constraint) {
        expect(DB::scalar("SELECT convalidated FROM pg_constraint WHERE conrelid = 'iomdms.stock_handovers'::regclass AND conname = ?", [$constraint]))->toBeTrue();
    }
    $fixture = companyReturnFixture($this);
    $offer = offerCompanyReturn($this, $fixture);
    confirmCustodyOffer($this, $offer, $fixture['supervisor'], $fixture['items']);
    expect(app(CompanyStockReturn::class)->read(DB::table('iomdms.route_assignments')->where('assign_id', $fixture['journey'])->first())['settled'])->toBeTrue();
});
