<?php

use App\Manufacturing\RecordWorkerProgress;
use App\Manufacturing\WorkerMyNets;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/RouteDeliveryFixtures.php';

function workerSectionFixture($test, int $received = 3, int $companyReceived = 3): array
{
    $f = routeDeliveryFixture(3);
    DB::table('iomdms.zones')->where('zone_id', $f['zone'])->update(['delivery_day' => 1]);
    $f['stock']->forceFill(['status' => 'nets_assigned', 'net_type_id' => $f['net']->getKey()])->save();
    DB::table('iomdms.route_assignments')->where('assign_id', $f['journey'])->update(['status' => 'scheduled', 'started_at' => null]);
    $company = (string) Str::uuid();
    $test->actingAs($f['supervisor'])->post(route('supervisor.stock-custody.issue', [$f['journey'], $f['stock']->getKey()]), ['confirmed' => true, 'submission_id' => $company, 'item_ids' => $f['items']])->assertRedirect()->assertSessionHasNoErrors();
    confirmCustodyOffer($test, $company, $f['driver'], array_slice($f['items'], 0, $companyReceived));
    $test->actingAs($f['driver'])->post(route('driver.routes.start', $f['journey']), ['confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
    $test->travel(1)->seconds();
    $test->post(route('driver.routes.simulate-arrival', [$f['journey'], $f['stop']]), ['confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
    $visit = DB::table('iomdms.route_stop_visits')->where('route_assignment_id', $f['journey'])->value('visit_id');
    $test->travel(1)->seconds();
    $payload = routeTransferPayload($f, array_fill_keys(array_slice($f['items'], 0, $companyReceived), 'transferred'));
    $test->postJson(route('driver.stock-route.deliver', [$f['journey'], $visit]), $payload)->assertOk();
    confirmCustodyOffer($test, $payload['submission_id'], $f['worker'], array_slice($f['items'], 0, $received));

    return $f;
}

function sectionBody(array $sections = [], int $revision = 0, int $progress = 0): array
{
    return ['sections' => array_replace(array_fill_keys(RecordWorkerProgress::SECTION_KEYS, 0), $sections),
        'expected_revision' => $revision, 'expected_progress_percent' => $progress, 'submission_id' => (string) Str::uuid()];
}

function readWorkerNets(array $f, array $filters = []): array
{
    $request = custodySessionRequest($f['worker']->getKey());
    $request->merge($filters);

    return app(WorkerMyNets::class)->read($request);
}
