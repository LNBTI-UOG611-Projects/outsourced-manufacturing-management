<?php

use App\Distribution\ReceiverVerification;
use App\Manufacturing\LegacyMissingNetReconciliation;
use App\Manufacturing\RecordWorkerProgress;
use App\Models\StockItem;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../../Support/RouteDeliveryFixtures.php';

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-07T08:00:00+05:30'));
    config(['onboarding.profile_photo_required' => false, 'driver_journey.simulate_arrival' => true, 'manufacturing.worker_progress' => true, 'manufacturing.verification' => true]);
});

afterEach(fn () => $this->travelBack());

function netFoundationFixture(): array
{
    $f = routeDeliveryFixture(3);
    DB::table('iomdms.zones')->where('zone_id', $f['zone'])->update(['delivery_day' => 1]);
    $f['stock']->forceFill(['status' => 'nets_assigned', 'net_type_id' => $f['net']->getKey()])->save();
    DB::table('iomdms.route_assignments')->where('assign_id', $f['journey'])->update(['status' => 'scheduled', 'started_at' => null]);

    return $f;
}

function netCompanyOffer($test, array $f): string
{
    $id = (string) Str::uuid();
    $test->actingAs($f['supervisor'])->post(route('supervisor.stock-custody.issue', [$f['journey'], $f['stock']->getKey()]), ['confirmed' => true, 'submission_id' => $id, 'item_ids' => $f['items']])->assertRedirect()->assertSessionHasNoErrors();

    return $id;
}

function netWorkerOffer($test, array $f): string
{
    $company = netCompanyOffer($test, $f);
    confirmCustodyOffer($test, $company, $f['driver'], $f['items']);
    $test->actingAs($f['driver'])->post(route('driver.routes.start', $f['journey']), ['confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
    $test->travel(1)->seconds();
    $test->post(route('driver.routes.simulate-arrival', [$f['journey'], $f['stop']]), ['confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
    $visit = DB::table('iomdms.route_stop_visits')->where('route_assignment_id', $f['journey'])->value('visit_id');
    $test->travel(1)->seconds();
    $payload = routeTransferPayload($f, array_fill_keys($f['items'], 'transferred'));
    $test->postJson(route('driver.stock-route.deliver', [$f['journey'], $visit]), $payload)->assertOk();

    return $payload['submission_id'];
}

function netDefect($test, array $f, string $item): string
{
    $id = (string) Str::uuid();
    $test->actingAs($f['worker'])->postJson(route('worker.net-defects.store', $item), ['submission_id' => $id, 'description' => 'The sealed pack contains torn mesh and cannot be manufactured.'])->assertCreated();

    return $id;
}

function netResolve($test, array $f, string $item, string $issue, string $outcome)
{
    $test->travel(1)->seconds();

    return $test->actingAs($f['supervisor'])->patchJson(route('supervisor.production-items.resolve', [$item, $issue]), ['resolution_note' => 'Inspected the physical stock and confirmed the documented decision.', 'resolution_outcome' => $outcome]);
}

test('Company receipt leaves NETs planned and pending offers create no discrepancy', function () {
    $f = netFoundationFixture();
    $id = netCompanyOffer($this, $f);
    $this->assertDatabaseCount('iomdms.stock_item_discrepancies', 0);
    confirmCustodyOffer($this, $id, $f['driver'], $f['items']);
    expect(DB::table('iomdms.stock_items')->where('stock_id', $f['stock']->getKey())->pluck('status')->all())->toBe(['planned', 'planned', 'planned']);
    $this->assertDatabaseCount('iomdms.stock_item_discrepancies', 0);
});

test('Worker acceptance alone starts accepted NETs at zero and missing NETs remain planned', function (int $received) {
    $f = netFoundationFixture();
    $id = netWorkerOffer($this, $f);
    $this->assertDatabaseCount('iomdms.stock_item_discrepancies', 0);
    confirmCustodyOffer($this, $id, $f['worker'], array_slice($f['items'], 0, $received));
    foreach ($f['items'] as $index => $item) {
        $this->assertDatabaseHas('iomdms.stock_items', ['item_id' => $item, 'status' => $index < $received ? 'in_progress' : 'planned', 'progress_percent' => 0, 'completed_at' => null, 'verified_at' => null]);
    }
    expect(DB::table('iomdms.stock_item_discrepancies')->count())->toBe(3 - $received);
    $reports = DB::table('iomdms.stock_item_discrepancies')->get();
    foreach ($reports as $report) {
        expect($report->reported_by)->toBe($f['worker']->getKey())->and($report->originating_handover_id)->toBe($id)->and($report->status)->toBe('open');
    }
    $before = DB::table('iomdms.audit_logs')->count();
    confirmCustodyOffer($this, $id, $f['worker'], array_slice($f['items'], 0, $received));
    expect(DB::table('iomdms.audit_logs')->count())->toBe($before)->and(DB::table('iomdms.stock_item_discrepancies')->count())->toBe(3 - $received);
})->with([3, 2, 0]);

test('Company partial and failed receipts create exact atomic missing reports attributed to the Driver', function (int $received) {
    $f = netFoundationFixture();
    $id = netCompanyOffer($this, $f);
    $this->travel(1)->seconds();
    $payload = ['confirmed' => true, 'received_ids' => array_slice($f['items'], 0, $received), 'not_received_confirmed' => true];
    $this->actingAs($f['driver'])->postJson(route('stock-receipts.confirm', $id), $payload)->assertUnprocessable()->assertJsonValidationErrors('missing_description');
    $this->assertDatabaseHas('iomdms.stock_handovers', ['handover_id' => $id, 'status' => 'pending']);
    $this->assertDatabaseCount('iomdms.stock_item_discrepancies', 0);
    confirmCustodyOffer($this, $id, $f['driver'], array_slice($f['items'], 0, $received));
    $header = DB::table('iomdms.stock_handovers')->where('handover_id', $id)->first();
    $issues = DB::table('iomdms.stock_item_discrepancies')->get();
    expect($issues)->toHaveCount(3 - $received);
    foreach ($issues as $issue) {
        expect($issue->reported_by)->toBe($f['driver']->getKey())->and($issue->reported_at)->toBe($header->receiver_confirmed_at)
            ->and($issue->category)->toBe('missing_item')->and($issue->originating_handover_id)->toBe($id)->and($issue->report_source)->toBe('receiver_confirmation');
        $this->assertDatabaseHas('iomdms.stock_handover_items', ['handover_id' => $id, 'stock_item_id' => $issue->stock_item_id, 'outcome' => 'not_transferred', 'missing' => true]);
        $this->assertDatabaseHas('iomdms.stock_items', ['item_id' => $issue->stock_item_id, 'status' => 'planned']);
    }
})->with([2, 0]);

test('defect reporting requires actual Worker custody and refuses injected identities', function () {
    $f = netFoundationFixture();
    $url = route('worker.net-defects.store', $f['items'][0]);
    $data = ['submission_id' => (string) Str::uuid(), 'description' => 'The sealed mesh is torn and manufacturing cannot continue.'];
    $this->actingAs($f['worker'])->postJson($url, $data)->assertUnprocessable();
    $this->postJson($url, [...$data, 'reported_by' => $f['supervisor']->getKey()])->assertUnprocessable();
    $offer = netWorkerOffer($this, $f);
    confirmCustodyOffer($this, $offer, $f['worker'], $f['items']);
    $this->postJson($url, [...$data, 'description' => 'bad'])->assertUnprocessable();
    $this->postJson($url, $data)->assertCreated()->assertJsonPath('status', 'open');
    $this->postJson($url, $data)->assertOk()->assertJsonPath('saved', false);
    $this->postJson($url, [...$data, 'submission_id' => (string) Str::uuid()])->assertUnprocessable();
    $other = netFoundationFixture();
    $this->actingAs($other['worker'])->postJson($url, $data)->assertNotFound();
    $this->actingAs($f['driver'])->postJson($url, $data)->assertForbidden();
    $this->assertDatabaseCount('iomdms.stock_item_discrepancies', 1);
});

test('open defect blocks progress and Supervisor usable decision unblocks without custody mutation', function () {
    $f = netFoundationFixture();
    $offer = netWorkerOffer($this, $f);
    confirmCustodyOffer($this, $offer, $f['worker'], $f['items']);
    $item = $f['items'][0];
    $id = netDefect($this, $f, $item);
    $this->patchJson(route('worker.weekly-stock.progress', $item), ['sections' => 1, 'expected_progress_percent' => 0])->assertUnprocessable()->assertJsonValidationErrors('progress');
    $this->assertDatabaseHas('iomdms.stock_items', ['item_id' => $item, 'status' => 'in_progress', 'progress_percent' => 0]);
    $before = DB::table('iomdms.stock_handovers')->orderBy('handover_id')->get();
    netResolve($this, $f, $item, $id, 'usable')->assertOk()->assertJsonPath('saved', true);
    $this->actingAs($f['worker'])->patchJson(route('worker.weekly-stock.progress', $item), ['sections' => 1, 'expected_progress_percent' => 0])->assertOk();
    $this->assertDatabaseHas('iomdms.stock_items', ['item_id' => $item, 'status' => 'in_progress', 'progress_percent' => 20]);
    expect(DB::table('iomdms.stock_handovers')->orderBy('handover_id')->get())->toEqual($before);
});

test('confirmed defect or justified cancellation preserve real unfinished progress and are not payable', function (string $decision) {
    $f = netFoundationFixture();
    $offer = netWorkerOffer($this, $f);
    confirmCustodyOffer($this, $offer, $f['worker'], $f['items']);
    $item = $f['items'][0];
    app(RecordWorkerProgress::class)->record($f['worker']->getKey(), $item, 2, 0);
    $id = netDefect($this, $f, $item);
    $headers = DB::table('iomdms.stock_handovers')->orderBy('handover_id')->get();
    $lines = DB::table('iomdms.stock_handover_items')->orderBy('handover_id')->orderBy('stock_item_id')->get();
    netResolve($this, $f, $item, $id, $decision)->assertOk();
    $this->assertDatabaseHas('iomdms.stock_items', ['item_id' => $item, 'status' => $decision, 'progress_percent' => 40, 'completed_at' => null, 'verified_at' => null, 'verified_by' => null, 'monthly_earning_id' => null]);
    expect(StockItem::findOrFail($item)->eligibleForEarnings())->toBeFalse()
        ->and(DB::table('iomdms.stock_handovers')->orderBy('handover_id')->get())->toEqual($headers)
        ->and(DB::table('iomdms.stock_handover_items')->orderBy('handover_id')->orderBy('stock_item_id')->get())->toEqual($lines);
    $this->actingAs($f['worker'])->patchJson(route('worker.weekly-stock.progress', $item), ['sections' => 3, 'expected_progress_percent' => 40])->assertUnprocessable();
    expect(fn () => DB::transaction(fn () => DB::table('iomdms.stock_items')->where('item_id', $item)->update(['status' => 'in_progress'])))->toThrow(QueryException::class);
    expect(fn () => DB::transaction(fn () => DB::table('iomdms.stock_items')->where('item_id', $item)->update(['monthly_earning_id' => (string) Str::uuid()])))->toThrow(QueryException::class);
})->with(['not_manufactured', 'cancelled']);

test('missing NET inspection resolves without change or cancels without fabricated custody', function (string $decision) {
    $f = netFoundationFixture();
    $id = netCompanyOffer($this, $f);
    confirmCustodyOffer($this, $id, $f['driver'], array_slice($f['items'], 0, 2));
    $item = $f['items'][2];
    $issue = DB::table('iomdms.stock_item_discrepancies')->where('stock_item_id', $item)->value('discrepancy_id');
    $before = DB::table('iomdms.stock_handover_items')->orderBy('stock_item_id')->get();
    netResolve($this, $f, $item, $issue, $decision)->assertOk();
    $this->assertDatabaseHas('iomdms.stock_item_discrepancies', ['discrepancy_id' => $issue, 'status' => 'resolved', 'resolution_outcome' => $decision, 'resolved_by' => $f['supervisor']->getKey()]);
    $this->assertDatabaseHas('iomdms.stock_items', ['item_id' => $item, 'status' => $decision === 'cancelled' ? 'cancelled' : 'planned', 'progress_percent' => 0]);
    expect(DB::table('iomdms.stock_handover_items')->orderBy('stock_item_id')->get())->toEqual($before);
    netResolve($this, $f, $item, $issue, $decision)->assertOk()->assertJsonPath('saved', false);
    expect(fn () => DB::transaction(fn () => DB::table('iomdms.stock_item_discrepancies')->where('discrepancy_id', $issue)->update(['resolution_note' => 'Rewrite history'])))->toThrow(QueryException::class);
})->with(['resolved_without_change', 'cancelled']);

test('resolution requires permitted Supervisor zone meaningful notes and a valid structured decision', function () {
    $f = netFoundationFixture();
    $offer = netWorkerOffer($this, $f);
    confirmCustodyOffer($this, $offer, $f['worker'], $f['items']);
    $item = $f['items'][0];
    $id = netDefect($this, $f, $item);
    $url = route('supervisor.production-items.resolve', [$item, $id]);
    $data = ['resolution_note' => 'Inspected and resolved after physical stock review.', 'resolution_outcome' => 'not_manufactured'];
    $this->actingAs($f['worker'])->patchJson($url, $data)->assertForbidden();
    $this->actingAs($f['driver'])->patchJson($url, $data)->assertForbidden();
    $other = netFoundationFixture();
    $this->actingAs($other['supervisor'])->patchJson($url, $data)->assertNotFound();
    $this->actingAs($f['supervisor'])->patchJson($url, [...$data, 'resolution_note' => 'ok'])->assertUnprocessable();
    $this->patchJson($url, [...$data, 'resolved_by' => $other['supervisor']->getKey()])->assertUnprocessable();
    $this->patchJson($url, [...$data, 'resolution_outcome' => 'arbitrary'])->assertUnprocessable();
    $this->patchJson($url, [...$data, 'resolution_outcome' => 'investigating'])->assertOk();
    $this->assertDatabaseHas('iomdms.audit_logs', ['entity_id' => $id, 'action' => 'stock_item_discrepancy_inspected']);
    $this->assertDatabaseHas('iomdms.stock_item_discrepancies', ['discrepancy_id' => $id, 'status' => 'open']);
    expect(fn () => DB::transaction(fn () => DB::table('iomdms.stock_items')->where('item_id', $item)->update(['status' => 'partially_completed'])))->toThrow(QueryException::class);
    expect(fn () => DB::transaction(fn () => DB::table('iomdms.stock_items')->where('item_id', $item)->update(['status' => 'cancelled'])))->toThrow(QueryException::class);
});

test('legacy missing reconciliation previews exact historical receiver evidence and executes idempotently on test fixtures', function () {
    $f = netFoundationFixture();
    $id = netCompanyOffer($this, $f);
    // Build a pre-upgrade finalized receipt through the same pending-to-finalized immutable trigger path.
    $header = DB::table('iomdms.stock_handovers')->where('handover_id', $id)->first();
    $facts = json_decode(DB::table('iomdms.audit_logs')->where('entity_id', $id)->where('action', 'stock_handover.offered')->value('new_values'), true);
    $this->travel(1)->seconds();
    $at = CarbonImmutable::now()->format('Y-m-d H:i:s.uP');
    $outcomes = [];
    foreach ($f['items'] as $index => $item) {
        $outcomes[$item] = $index < 2 ? 'transferred' : 'not_transferred';
        DB::table('iomdms.stock_handover_items')->where('handover_id', $id)->where('stock_item_id', $item)->update(['outcome' => $outcomes[$item], 'missing' => $index === 2, 'verified_by' => $f['driver']->getKey(), 'verified_at' => $at]);
    }
    DB::table('iomdms.stock_handovers')->where('handover_id', $id)->update(['status' => 'partial', 'handover_date' => $at, 'receiver_confirmed_at' => $at, 'receiver_confirmed_by' => $f['driver']->getKey()]);
    DB::table('iomdms.audit_logs')->insert(['actor_user_id' => $f['driver']->getKey(), 'entity_type' => 'stock_handover', 'entity_id' => $id, 'action' => 'stock_company_to_driver', 'timestamp' => $at,
        'old_values' => '{"status":"pending"}', 'new_values' => json_encode([...$facts, 'outcomes' => $outcomes, 'receiver_verified' => true], JSON_THROW_ON_ERROR)]);
    $before = DB::table('iomdms.stock_handovers')->where('handover_id', $id)->first();
    $service = app(LegacyMissingNetReconciliation::class);
    $preview = $service->preview();
    expect($preview['candidates'])->toHaveCount(1)->and($preview['review'])->toBe([])
        ->and($preview['candidates'][0]['item_id'])->toBe($f['items'][2])->and($preview['candidates'][0]['reported_by'])->toBe($f['driver']->getKey());
    $this->assertDatabaseCount('iomdms.stock_item_discrepancies', 0);
    DB::beginTransaction();
    try {
        $ambiguousAudit = (array) DB::table('iomdms.audit_logs')->where('entity_id', $id)->where('action', 'stock_company_to_driver')->first();
        unset($ambiguousAudit['audit_id']);
        DB::table('iomdms.audit_logs')->insert($ambiguousAudit);
        $ambiguous = $service->preview();
        expect($ambiguous['candidates'])->toBe([])->and($ambiguous['review'])->toHaveCount(1);
    } finally {
        DB::rollBack();
    }
    $this->travel(1)->hours();
    expect($service->execute())->toBe(1)->and($service->execute())->toBe(0);
    $issue = DB::table('iomdms.stock_item_discrepancies')->first();
    expect($issue->report_source)->toBe('legacy_reconciliation')->and(CarbonImmutable::parse($issue->reported_at)->equalTo(CarbonImmutable::parse($at)))->toBeTrue()
        ->and(CarbonImmutable::parse($issue->recorded_at)->greaterThan(CarbonImmutable::parse($issue->reported_at)))->toBeTrue()
        ->and($issue->status)->toBe('open')->and($issue->resolved_by)->toBeNull()
        ->and(DB::table('iomdms.stock_handovers')->where('handover_id', $id)->first())->toEqual($before);
    $this->assertDatabaseHas('iomdms.audit_logs', ['entity_id' => $issue->discrepancy_id, 'action' => 'legacy_missing_net_reconciled', 'actor_user_id' => null]);
    $this->artisan('iomdms:reconcile-missing-nets', ['--database' => 'iomdms_test', '--execute' => true])->assertFailed();
});

test('legacy stage progress rejects arbitrary percentages and completion remains timestamped and not payable', function () {
    $f = netFoundationFixture();
    $offer = netWorkerOffer($this, $f);
    confirmCustodyOffer($this, $offer, $f['worker'], $f['items']);
    $service = app(RecordWorkerProgress::class);
    $item = $f['items'][0];
    expect($service->recordPercent($f['worker']->getKey(), $item, 0, 0))->toBeFalse();
    expect($service->recordPercent($f['worker']->getKey(), $item, 20, 0))->toBeTrue();
    expect($service->recordPercent($f['worker']->getKey(), $item, 80, 20))->toBeTrue();
    $this->assertDatabaseHas('iomdms.stock_items', ['item_id' => $item, 'status' => 'in_progress', 'progress_percent' => 80, 'completed_at' => null]);
    $this->travel(1)->seconds();
    expect($service->recordPercent($f['worker']->getKey(), $item, 100, 80))->toBeTrue();
    $this->assertDatabaseHas('iomdms.stock_items', ['item_id' => $item, 'status' => 'completed', 'progress_percent' => 100, 'verified_at' => null]);
    expect(StockItem::findOrFail($item)->getRawOriginal('completed_at'))->not->toBeNull()
        ->and(StockItem::findOrFail($item)->eligibleForEarnings())->toBeFalse();
    $this->assertDatabaseCount('iomdms.monthly_earnings', 0);
});

test('receiver confirmation failure rolls back missing reports status changes and all handover outcomes', function () {
    $f = netFoundationFixture();
    $offer = netWorkerOffer($this, $f);
    $this->travel(1)->seconds();
    DB::listen(function (QueryExecuted $query) {
        if (str_contains($query->sql, 'audit_logs') && in_array('worker_manufacturing_started', $query->bindings, true)) {
            throw new RuntimeException('Synthetic failure after missing-report creation.');
        }
    });
    $request = custodySessionRequest($f['worker']->getKey());
    $request->merge(['confirmed' => true, 'not_received_confirmed' => true, 'received_ids' => array_slice($f['items'], 0, 2), 'missing_description' => 'The listed NET was not physically received in this synthetic delivery.']);
    expect(fn () => app(ReceiverVerification::class)->confirm($request, $offer))->toThrow(RuntimeException::class, 'Synthetic failure');
    $this->assertDatabaseCount('iomdms.stock_item_discrepancies', 0);
    $this->assertDatabaseHas('iomdms.stock_handovers', ['handover_id' => $offer, 'status' => 'pending', 'receiver_confirmed_at' => null]);
    expect(DB::table('iomdms.stock_handover_items')->where('handover_id', $offer)->where('outcome', 'pending')->count())->toBe(3);
    expect(DB::table('iomdms.stock_items')->where('stock_id', $f['stock']->getKey())->where('status', 'planned')->count())->toBe(3);
});

test('reconciliation skips native reports and never rewrites immutable receipts', function () {
    $f = netFoundationFixture();
    $id = netCompanyOffer($this, $f);
    confirmCustodyOffer($this, $id, $f['driver'], [$f['items'][0]]);
    expect(app(LegacyMissingNetReconciliation::class)->preview()['candidates'])->toBe([])
        ->and(app(LegacyMissingNetReconciliation::class)->execute())->toBe(0);
    $this->assertDatabaseCount('iomdms.stock_item_discrepancies', 2);
    expect(fn () => DB::transaction(fn () => DB::table('iomdms.stock_handover_items')->where('handover_id', $id)->update(['missing' => false])))->toThrow(QueryException::class);
});

test('extended discrepancy schema preserves legacy categories and resolved rows without invented outcomes', function () {
    $f = netFoundationFixture();
    $id = (string) Str::uuid();
    DB::table('iomdms.stock_item_discrepancies')->insert([
        'discrepancy_id' => $id, 'stock_item_id' => $f['items'][0], 'category' => 'handover_inconsistency', 'description' => 'Historical inspection of the original manifest.',
        'reported_by' => $f['supervisor']->getKey(), 'reported_at' => '2026-12-07T07:00:00+05:30', 'status' => 'resolved',
        'resolved_by' => $f['supervisor']->getKey(), 'resolution_note' => 'Historical investigation was completed.', 'resolved_at' => '2026-12-07T07:30:00+05:30',
    ]);
    $this->assertDatabaseHas('iomdms.stock_item_discrepancies', ['discrepancy_id' => $id, 'category' => 'handover_inconsistency', 'status' => 'resolved', 'resolution_outcome' => null, 'report_source' => 'legacy_manual']);
    expect(DB::scalar("SELECT count(*) FROM information_schema.tables WHERE table_schema = 'iomdms' AND table_type = 'BASE TABLE'"))->toBe(36);
    $this->assertDatabaseHas('public.migrations', ['migration' => '2026_12_25_000000_extend_net_manufacturing_workflow']);
    $this->assertDatabaseHas('public.migrations', ['migration' => '2026_12_25_000001_extend_net_discrepancy_provenance']);
});

test('database enforces unique missing linkage exact receiver provenance and structured new resolutions', function () {
    $f = netFoundationFixture();
    $id = netCompanyOffer($this, $f);
    confirmCustodyOffer($this, $id, $f['driver'], array_slice($f['items'], 0, 2));
    $row = (array) DB::table('iomdms.stock_item_discrepancies')->first();
    expect(fn () => DB::transaction(fn () => DB::table('iomdms.stock_item_discrepancies')->insert([...$row, 'discrepancy_id' => (string) Str::uuid()])))->toThrow(QueryException::class);
    expect(fn () => DB::transaction(fn () => DB::table('iomdms.stock_item_discrepancies')->insert([...$row, 'discrepancy_id' => (string) Str::uuid(), 'stock_item_id' => $f['items'][0]])))->toThrow(QueryException::class);
    expect(fn () => DB::transaction(fn () => DB::table('iomdms.stock_item_discrepancies')->where('discrepancy_id', $row['discrepancy_id'])->update([
        'status' => 'resolved', 'resolved_by' => $f['supervisor']->getKey(), 'resolution_note' => 'Inspected by the authorized Supervisor.', 'resolved_at' => CarbonImmutable::now()->toIso8601String(),
    ])))->toThrow(QueryException::class);
    $this->assertDatabaseCount('iomdms.stock_item_discrepancies', 1);
});
