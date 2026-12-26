<?php

use App\Distribution\SupervisorRoutePlanning;
use App\Manufacturing\NetDiscrepancies;
use App\Models\Stock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

require_once __DIR__.'/RouteDeliveryFixtures.php';

function companyReturnFixture(TestCase $test, int $quantity = 3, bool $completed = false, bool $defect = false): array
{
    $f = routeDeliveryFixture($quantity);
    workerManufacturingDelivery($f, array_fill_keys($f['items'], 'transferred'));
    DB::table('iomdms.stock_items')->whereIn('item_id', $f['items'])->update(['status' => $completed ? 'completed' : 'in_progress', 'progress_percent' => $completed ? 100 : 60,
        'completed_at' => $completed ? CarbonImmutable::now()->subMinute()->format('Y-m-d H:i:s.uP') : null]);
    $defectId = null;
    if ($defect) {
        $defectId = (string) Str::uuid();
        app(NetDiscrepancies::class)->workerReport(custodySessionRequest($f['worker']->getKey()), $f['items'][0], $defectId, 'Synthetic open manufacturing defect remains pending Company inspection.');
    }
    DB::table('iomdms.zones')->where('zone_id', $f['zone'])->update(['delivery_day' => 1]);
    DB::table('iomdms.route_assignments')->where('assign_id', $f['journey'])->update(['schedule_date' => '2026-12-14', 'status' => 'scheduled', 'started_at' => null]);
    $new = new Stock;
    $new->forceFill(['outside_worker_id' => $f['worker']->getKey(), 'week_start_date' => '2026-12-14', 'net_type_id' => $f['net']->getKey(), 'planned_quantity' => $quantity, 'status' => 'nets_assigned'])->saveOrFail();
    $newItems = [];
    for ($i = 0; $i < $quantity; $i++) {
        $newItems[] = DB::table('iomdms.stock_items')->insertGetId(stockItemRow([...$f, 'stock' => $new], 'RETURN-NEW-'.Str::uuid()), 'item_id');
    }
    $company = (string) Str::uuid();
    $test->actingAs($f['supervisor'])->post(route('supervisor.stock-custody.issue', [$f['journey'], $new->getKey()]), ['submission_id' => $company, 'confirmed' => true, 'item_ids' => $newItems])->assertRedirect()->assertSessionHasNoErrors();
    confirmCustodyOffer($test, $company, $f['driver'], $newItems);
    $test->post(route('driver.routes.start', $f['journey']), ['confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
    $test->post(route('driver.routes.arrival', [$f['journey'], $f['stop']]), ['confirmed' => true, 'latitude' => 7.15, 'longitude' => 80.05, 'accuracy' => 10, 'captured_at' => CarbonImmutable::now()->toIso8601String()])->assertRedirect()->assertSessionHasNoErrors();
    $visit = DB::table('iomdms.route_stop_visits')->where('route_assignment_id', $f['journey'])->where('route_stop_id', $f['stop'])->value('visit_id');
    $test->travel(1)->seconds();
    $delivery = (string) Str::uuid();
    $test->post(route('driver.stock-route.deliver', [$f['journey'], $visit]), ['confirmed' => true, 'submission_id' => $delivery, 'stock_id' => $new->getKey(), 'items' => array_map(fn ($id): array => ['item_id' => $id, 'outcome' => 'transferred'], $newItems)])->assertRedirect()->assertSessionHasNoErrors();
    confirmCustodyOffer($test, $delivery, $f['worker'], $newItems);
    $collection = (string) Str::uuid();
    $test->post(route('worker.stock-custody.collection', [$f['journey'], $f['stock']->getKey()]), ['confirmed' => true, 'submission_id' => $collection, 'item_ids' => $f['items']])->assertRedirect()->assertSessionHasNoErrors();
    confirmCustodyOffer($test, $collection, $f['driver'], $f['items']);
    $test->travel(1)->seconds();
    $test->post(route('driver.routes.complete-stop', [$f['journey'], $f['stop']]), ['confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();

    return $f + ['new_stock' => $new, 'new_items' => $newItems, 'visit' => $visit, 'defect' => $defectId];
}

function companyArrivalPayload(): array
{
    return ['confirmed' => true, ...SupervisorRoutePlanning::COMPANY, 'accuracy' => 10, 'captured_at' => CarbonImmutable::now()->toIso8601String()];
}

function offerCompanyReturn(TestCase $test, array $f, ?array $items = null): string
{
    $test->actingAs($f['driver'])->post(route('driver.routes.company-arrival', $f['journey']), companyArrivalPayload())->assertRedirect()->assertSessionHasNoErrors();
    $test->travel(1)->seconds();
    $id = (string) Str::uuid();
    $test->post(route('driver.routes.company-return', [$f['journey'], $f['stock']->getKey()]), ['confirmed' => true, 'submission_id' => $id, 'item_ids' => $items ?? $f['items']])->assertRedirect()->assertSessionHasNoErrors();

    return $id;
}
