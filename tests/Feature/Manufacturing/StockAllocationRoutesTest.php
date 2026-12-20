<?php

use App\Models\NetType;
use App\Models\Stock;
use App\Models\User;
use App\NetTypeStatus;
use App\StockStatus;
use App\UserRole;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/../../Support/StockItemFixtures.php';

function routeAllocationBody(array $fixture, int $quantity = 3): array
{
    return [
        'expected' => stockItemExpected($fixture['stock']),
        'lines' => [['net_type_id' => $fixture['net']->getKey(), 'quantity' => $quantity]],
        'expected_rates' => [$fixture['net']->getKey() => $fixture['net']->unit_mfg_price],
    ];
}

beforeEach(function () {
    config(['manufacturing.weekly_stock_allocation' => true]);
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 09:00:00', Stock::BUSINESS_TIMEZONE));
});

afterEach(fn () => CarbonImmutable::setTestNow());

test('even an enabled flag cannot expose application allocation in production', function () {
    $fixture = stockItemFixture();
    $stock = $fixture['stock'];
    $token = Str::random(40);
    $this->actingAs($fixture['supervisor'])->withSession(['_token' => $token])->withHeader('X-CSRF-TOKEN', $token);
    $environment = app()->environment();
    app()->instance('env', 'production');
    try {
        $this->getJson(route('supervisor.weekly-stock.allocation.show', $stock))->assertNotFound();
        $this->postJson(route('supervisor.weekly-stock.allocation.store', $stock), routeAllocationBody($fixture))->assertNotFound();
        $this->postJson(route('supervisor.weekly-stock.allocation.alternatives', $stock), [
            'scope' => 'full_allocation', 'lines' => routeAllocationBody($fixture)['lines'],
        ])->assertNotFound();
    } finally {
        app()->instance('env', $environment);
    }
    expect($stock->items()->count())->toBe(0);
});

test('the enabled application checks account, profile, role, verification and zone before allocation', function (string $scenario, int $status) {
    $fixture = stockItemFixture();
    $actor = $fixture['supervisor'];
    switch ($scenario) {
        case 'guest':
            $actor = null;
            break;
        case 'manager':
            $actor = $fixture['manager'];
            break;
        case 'unverified':
            $actor->forceFill(['email_verified_at' => null])->save();
            break;
        case 'missing profile':
            $actor = User::factory()->create(['role' => UserRole::Supervisor]);
            break;
        case 'inactive account':
            $actor->forceFill(['account_status' => 'deactivated'])->save();
            break;
        case 'inactive staff':
            DB::table('iomdms.company_staff')->where('user_id', $actor->user_id)->update(['onboarding_status' => 'pending', 'onboarding_completed_at' => null]);
            break;
        case 'other zone':
            $actor = stockItemFixture()['supervisor'];
            break;
    }
    if ($actor !== null) {
        $this->actingAs($actor);
    }
    $this->postJson(route('supervisor.weekly-stock.allocation.store', $fixture['stock']), routeAllocationBody($fixture))->assertStatus($status);
    expect($fixture['stock']->items()->count())->toBe(0);
})->with([
    ['guest', 401], ['manager', 403], ['unverified', 403], ['missing profile', 403],
    ['inactive account', 401], ['inactive staff', 403], ['other zone', 404],
]);

test('the registered action creates single or multiple types and returns the original local items URL', function (bool $multi) {
    $fixture = stockItemFixture();
    $stock = $fixture['stock'];
    $other = NetType::query()->create(['type_name' => 'Route allocation test', 'unit_mfg_price' => '12.10']);
    stockItemQualify($fixture['worker']->user_id, $other->getKey(), 1);
    $data = routeAllocationBody($fixture, $multi ? 2 : 3);
    if ($multi) {
        $data['lines'][] = ['net_type_id' => $other->getKey(), 'quantity' => 1];
        $data['expected_rates'][$other->getKey()] = $other->unit_mfg_price;
    }
    $context = ['outside_worker_id' => $fixture['worker']->user_id, 'week_start_date' => '2026-12-07', 'return_page' => 2];
    $url = route('supervisor.weekly-stock.allocation.store', ['stockId' => $stock->getKey(), ...$context]);
    $itemsUrl = route('supervisor.weekly-stock.items', ['stockId' => $stock->getKey(), ...$context]);
    $this->actingAs($fixture['supervisor'])->postJson($url, $data)->assertCreated()->assertJsonPath('itemsUrl', $itemsUrl);
    $this->postJson($url, $data)->assertConflict()->assertJsonPath('status', 'already_allocated')->assertJsonPath('itemsUrl', $itemsUrl);
    expect($stock->items()->count())->toBe(3)
        ->and($stock->items()->pluck('unique_net_no')->unique())->toHaveCount(3);
})->with(['single' => false, 'multiple' => true]);

test('registered submissions reject invalid inputs and authoritative changes without modifying items', function (string $scenario, int $status, string $error) {
    $fixture = stockItemFixture();
    $stock = $fixture['stock'];
    $payload = routeAllocationBody($fixture);
    $net = $fixture['net']->getKey();
    match ($scenario) {
        'numeric string' => $payload['lines'][0]['quantity'] = '3',
        'total' => $payload['lines'][0]['quantity'] = 2,
        'duplicate' => $payload['lines'][] = ['net_type_id' => strtoupper($net), 'quantity' => 1],
        'capacity' => DB::table('iomdms.worker_qualifications')->where('net_type_id', $net)->update(['weekly_capacity' => 2]),
        'unavailable' => DB::table('iomdms.availability_requests')->insert([
            'outside_worker_id' => $fixture['worker']->user_id, 'week_start_date' => '2026-12-07',
            'request_type' => 'unavailable', 'status' => 'approved',
        ]),
        'stale' => $stock->update(['planned_quantity' => 4]),
        'locked off' => config(['manufacturing.weekly_stock_allocation' => false]),
        'generation' => DB::statement('DROP SEQUENCE iomdms.stock_item_net_no_seq'),
    };
    $response = $this->actingAs($fixture['supervisor'])->postJson(route('supervisor.weekly-stock.allocation.store', $stock), $payload)->assertStatus($status);
    if ($error !== '') {
        $response->assertJsonValidationErrors(str_replace('{net}', $net, $error));
    }
    expect($stock->items()->count())->toBe(0);
})->with([
    ['numeric string', 422, 'lines.0.quantity'], ['total', 422, 'lines'], ['duplicate', 422, 'lines.0.net_type_id'],
    ['capacity', 422, 'capacity.{net}'], ['unavailable', 422, 'availability'], ['stale', 409, 'stale_stock'],
    ['locked off', 404, ''], ['generation', 503, 'generation'],
]);

describe('allocation read routes', function () {
    beforeEach(fn () => DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ'));

    test('local opt-in resolves the real allocation page', function () {
        $fixture = stockItemFixture();
        $environment = app()->environment();
        app()->instance('env', 'local');
        try {
            $this->actingAs($fixture['supervisor'])->getJson(route('supervisor.weekly-stock.allocation.show', $fixture['stock']))
                ->assertOk()->assertJsonPath('eligibility.eligible', true);
        } finally {
            app()->instance('env', $environment);
        }
    });

    test('the allocation page uses fixed context, real eligible rates and server-built return navigation', function () {
        $fixture = stockItemFixture();
        $stock = $fixture['stock'];
        $worker = $fixture['worker'];
        $inactive = NetType::query()->create(['type_name' => 'Inactive test fixture', 'unit_mfg_price' => '17.10']);
        $inactive->forceFill(['status' => NetTypeStatus::Inactive])->save();
        stockItemQualify($worker->user_id, $inactive->getKey());
        NetType::query()->create(['type_name' => 'Unqualified advice-only fixture', 'unit_mfg_price' => '20.00']);
        DB::table('iomdms.availability_requests')->insert([
            'outside_worker_id' => $worker->user_id, 'week_start_date' => '2026-12-07', 'request_type' => 'quantity_change',
            'requested_qty' => 4, 'status' => 'approved',
        ]);

        $this->actingAs($fixture['supervisor'])->get(route('supervisor.weekly-stock.allocation.show', [
            'stockId' => $stock->getKey(), 'outside_worker_id' => $worker->user_id, 'return_page' => 2,
        ]))->assertOk()->assertInertia(fn (Assert $page) => $page->component('supervisor/weekly-stock/allocate')
            ->where('stock.outside_worker_id', $worker->user_id)->where('stock.worker_name', $worker->name)
            ->where('stock.zone_name', 'Item Fixture Zone')->where('stock.week_start_date', '2026-12-07')
            ->where('stock.planned_quantity', 3)->where('eligibility.eligible', true)
            ->has('netTypes', 1)->where('netTypes.0.net_type_id', $fixture['net']->getKey())
            ->has('adviceNetTypes', 2)
            ->where('netTypes.0.remaining', 1000)->where('netTypes.0.unit_mfg_price', '120.50')
            ->where('availability.remainingOverall', 4)
            ->where('backUrl', route('supervisor.weekly-stock.index', ['outside_worker_id' => $worker->user_id, 'page' => 2])));
        $this->getJson(route('supervisor.weekly-stock.allocation.show', ['stockId' => $stock->getKey(), 'return_page' => 0]))->assertNotFound();
        $stock->update(['planned_quantity' => 1001]);
        $this->getJson(route('supervisor.weekly-stock.allocation.show', $stock))->assertOk()
            ->assertJsonPath('eligibility.eligible', false)->assertJsonStructure(['eligibility' => ['blocked' => ['oversized_stock']]]);
    });

    test('the list offers allocation for eligible rows and preserves View and Edit eligibility', function () {
        $fixture = stockItemFixture();
        $stock = $fixture['stock'];
        $worker = $fixture['worker'];
        $newHeader = function (string $week, StockStatus $status, int $quantity = 3) use ($worker): Stock {
            $header = new Stock(['outside_worker_id' => $worker->user_id, 'week_start_date' => $week, 'planned_quantity' => $quantity]);
            $header->status = $status;
            $header->save();

            return $header;
        };
        $populate = $newHeader('2026-12-14', StockStatus::Planned);
        DB::table('iomdms.stock_items')->insert(stockItemRow([...$fixture, 'stock' => $populate], 'OLD-UI-ITEM'));
        $newHeader('2026-11-30', StockStatus::Planned);
        $newHeader('2026-12-21', StockStatus::Cancelled);
        $newHeader('2026-12-28', StockStatus::Completed);
        $newHeader('2027-01-04', StockStatus::InProgress);
        $newHeader('2027-01-11', StockStatus::Planned, 1001);
        $blocked = $newHeader('2027-01-18', StockStatus::Planned);
        DB::table('iomdms.availability_requests')->insert([
            'outside_worker_id' => $worker->user_id, 'week_start_date' => '2027-01-18', 'request_type' => 'unavailable', 'status' => 'approved',
        ]);
        $this->actingAs($fixture['supervisor'])->get(route('supervisor.weekly-stock.index'))
            ->assertInertia(fn (Assert $page) => $page->has('batches.data', 8)
                ->where('batches.data', fn ($rows) => $rows->where('allocatable', true)->pluck('stock_id')->all() === [$stock->getKey()]
                    && $rows->firstWhere('stock_id', $populate->getKey())['manageable'] === false
                    && $rows->firstWhere('stock_id', $blocked->getKey())['manageable'] === true));
        $this->get(route('supervisor.weekly-stock.items', $stock))->assertInertia(fn (Assert $page) => $page
            ->where('allocationUrl', route('supervisor.weekly-stock.allocation.show', $stock)));
        $this->get(route('supervisor.weekly-stock.items', $populate))->assertInertia(fn (Assert $page) => $page
            ->where('allocationUrl', null)->where('items.total', 1));
    });

    test('the registered advice action reports remaining capacities and creates no records', function () {
        $origin = stockItemFixture();
        $alternative = stockItemFixture(4);
        $outsider = stockItemFixture();
        DB::table('iomdms.outside_workers')->where('user_id', $alternative['worker']->user_id)->update(['zone_id' => $origin['zone']]);
        stockItemQualify($alternative['worker']->user_id, $origin['net']->getKey(), 9);
        stockItemQualify($outsider['worker']->user_id, $origin['net']->getKey(), 9);
        $route = route('supervisor.weekly-stock.allocation.alternatives', $origin['stock']);
        $before = [Stock::count(), DB::table('iomdms.stock_items')->count()];
        $netId = $origin['net']->getKey();
        $this->actingAs($origin['supervisor'])->postJson($route, [
            'scope' => 'full_allocation', 'lines' => [['net_type_id' => $netId, 'quantity' => 3]],
        ])->assertOk()->assertJsonPath('scope', 'full_allocation')->assertJsonCount(1, 'workers')
            ->assertJsonPath('workers.0.outside_worker_id', $alternative['worker']->user_id)
            ->assertJsonPath('workers.0.workflow', 'edit_existing')->assertJsonPath('workers.0.remaining_by_type.'.$netId, 9);
        $this->postJson($route, ['scope' => 'single_type', 'lines' => [['net_type_id' => $netId, 'quantity' => 1]]])
            ->assertOk()->assertJsonPath('scope', 'single_type')->assertJsonPath('workers.0.workflow', 'review_existing');
        expect([Stock::count(), DB::table('iomdms.stock_items')->count()])->toBe($before);
    });
});
