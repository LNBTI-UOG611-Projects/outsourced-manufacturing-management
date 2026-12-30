<?php

use App\Http\Controllers\Manufacturing\WeeklyStockController;
use App\Manufacturing\StockAllocationValidator;
use App\Models\NetType;
use App\Models\Stock;
use App\Models\User;
use App\NetTypeStatus;
use App\StockStatus;
use App\UserRole;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

require_once __DIR__.'/../../Support/StockItemFixtures.php';

function allocationBody(array $fixture, ?array $lines = null): array
{
    $lines ??= [['net_type_id' => $fixture['net']->getKey(), 'quantity' => $fixture['stock']->getRawOriginal('planned_quantity')]];

    return [
        'expected' => stockItemExpected($fixture['stock']),
        'lines' => $lines,
        'expected_rates' => stockItemExpectedRates($lines),
    ];
}

function allocationRequest(string $workerId, string $type, string $status = 'approved', ?int $quantity = null): void
{
    DB::table('iomdms.availability_requests')->insert([
        'outside_worker_id' => $workerId, 'week_start_date' => '2026-12-07',
        'requested_capacity_percent' => $type === 'unavailable' ? 0 : ($quantity ?? 100), 'status' => $status,
    ]);
}

function allocationSequenceState(): array
{
    return (array) DB::selectOne('SELECT last_value, is_called FROM iomdms.stock_item_net_no_seq');
}

function allocationAlternative(array $fixture, string $id): User
{
    $worker = User::factory()->create(['user_id' => $id, 'role' => UserRole::Worker]);
    DB::table('iomdms.company_staff')->insert(['user_id' => $id, 'employee_code' => 'A-'.$id, 'onboarding_status' => 'completed', 'onboarding_completed_at' => now()]);
    DB::table('iomdms.outside_workers')->insert(['user_id' => $id, 'zone_id' => $fixture['zone'], 'address' => 'Synthetic fixture']);

    return $worker;
}

function allocationHeader(string $workerId, int $quantity, StockStatus $status = StockStatus::Planned): Stock
{
    $stock = new Stock(['outside_worker_id' => $workerId, 'week_start_date' => '2026-12-07', 'planned_quantity' => $quantity]);
    $stock->status = $status;
    $stock->save();

    return $stock;
}

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 09:00:00', Stock::BUSINESS_TIMEZONE));
    Route::middleware(['web', 'auth', 'verified', 'role:supervisor'])->prefix('__allocation_test')->group(function () {
        Route::post('{stockId}', [WeeklyStockController::class, 'allocate'])->whereUuid('stockId');
        Route::get('{stockId}', [WeeklyStockController::class, 'allocationOptions'])->whereUuid('stockId');
        Route::post('{stockId}/alternatives', [WeeklyStockController::class, 'allocationAlternatives'])->whereUuid('stockId');
    });
});

afterEach(fn () => CarbonImmutable::setTestNow());

test('single and multiple qualified types allocate atomically at the exact limits and safely reject replay', function (bool $multi) {
    $fixture = stockItemFixture(4);
    $worker = $fixture['worker']->user_id;
    $net = $fixture['net']->getKey();
    $firstQuantity = $multi ? 3 : 4;
    DB::table('iomdms.worker_qualifications')->where('outside_worker_id', $worker)->update(['weekly_capacity' => $firstQuantity]);
    allocationRequest($worker, 'quantity_change', quantity: 100);
    $lines = [['net_type_id' => strtoupper($net), 'quantity' => $firstQuantity]];
    if ($multi) {
        $second = NetType::query()->create(['type_name' => 'Second test type', 'unit_mfg_price' => '0.09']);
        stockItemQualify($worker, $second->getKey(), 1);
        $lines[] = ['net_type_id' => $second->getKey(), 'quantity' => 1];
    }
    $stock = $fixture['stock'];
    $url = '/__allocation_test/'.$stock->getKey().'?return_page=3';
    $itemsUrl = route('supervisor.weekly-stock.items', ['stockId' => $stock->getKey(), 'return_page' => 3]);
    $this->actingAs($fixture['supervisor'])->postJson($url, allocationBody($fixture, $lines))
        ->assertCreated()->assertExactJson(['status' => 'allocated', 'itemsUrl' => $itemsUrl]);
    $items = $stock->items()->orderBy('unique_net_no')->get();
    expect($items)->toHaveCount(4)->and($stock->refresh()->status)->toBe(StockStatus::NetsAssigned);
    $first = (int) substr($items[0]->unique_net_no, 4);
    foreach ($items as $index => $item) {
        expect($item->unique_net_no)->toBe('NET-'.str_pad((string) ($first + $index), 6, '0', STR_PAD_LEFT))
            ->and($item->getRawOriginal('status'))->toBe('planned')
            ->and($item->progress_percent)->toBe(0)
            ->and($item->applied_unit_price)->toBe($index < $firstQuantity ? '120.50' : '0.09')
            ->and([$item->completed_at, $item->verified_at, $item->verified_by, $item->monthly_earning_id])->toBe([null, null, null, null]);
    }
    $state = allocationSequenceState();
    $this->postJson($url, allocationBody($fixture, $lines))->assertConflict()
        ->assertJsonPath('status', 'already_allocated')->assertJsonPath('itemsUrl', $itemsUrl);
    expect(allocationSequenceState())->toBe($state)->and($stock->items()->count())->toBe(4);
})->with(['single' => false, 'multiple' => true]);

test('quantity reaches 1000 and an oversized existing empty header can be edited down or cancelled', function () {
    $fixture = stockItemFixture(1001);
    $stock = $fixture['stock'];
    $url = '/__allocation_test/'.$stock->getKey();
    $lines = [['net_type_id' => $fixture['net']->getKey(), 'quantity' => 1000]];
    $this->actingAs($fixture['supervisor'])->postJson($url, allocationBody($fixture, $lines))
        ->assertUnprocessable()->assertJsonValidationErrors('oversized_stock');
    $this->patchJson(route('supervisor.weekly-stock.update', $stock), [...stockItemExpected($stock), 'planned_quantity' => 1000])
        ->assertRedirect();
    $stock->refresh();
    $this->postJson($url, allocationBody($fixture, $lines))->assertCreated();
    expect($stock->items()->count())->toBe(1000);
    $replacement = allocationHeader($fixture['worker']->user_id, 1001, StockStatus::Cancelled);
    $another = allocationHeader(allocationAlternative($fixture, (string) Str::uuid())->user_id, 1001);
    $this->postJson(route('supervisor.weekly-stock.cancel', $another))->assertRedirect();
    expect($another->refresh()->status)->toBe(StockStatus::Cancelled)->and($replacement->planned_quantity)->toBe(1001);
});

test('real qualification and availability rejections consume no numbering', function (string $scenario, string $key) {
    $fixture = stockItemFixture();
    $worker = $fixture['worker']->user_id;
    $net = $fixture['net']->getKey();
    $qualifications = DB::table('iomdms.worker_qualifications')->where('outside_worker_id', $worker);
    $lines = null;
    match ($scenario) {
        'missing' => $qualifications->delete(),
        'zero' => $qualifications->update(['weekly_capacity' => 0]),
        'short', 'extra overall' => $qualifications->update(['weekly_capacity' => 2]),
        'inactive' => $fixture['net']->forceFill(['status' => NetTypeStatus::Inactive])->save(),
        'discontinued' => $fixture['net']->forceFill(['status' => NetTypeStatus::Discontinued])->save(),
        'unavailable', 'conflict' => allocationRequest($worker, 'unavailable'),
        'overall' => allocationRequest($worker, 'quantity_change', quantity: 0),
        'duplicate' => allocationRequest($worker, 'quantity_change', quantity: 3),
        default => null,
    };
    if (in_array($scenario, ['extra overall', 'conflict', 'duplicate'], true)) {
        if ($scenario !== 'extra overall') {
            expect(fn () => DB::transaction(fn () => allocationRequest($worker, 'quantity_change', quantity: 3)))->toThrow(UniqueConstraintViolationException::class);
            $this->assertDatabaseCount('iomdms.stock_items', 0);

            return;
        }
        allocationRequest($worker, 'quantity_change', quantity: 99);
    }
    if ($scenario === 'one invalid type') {
        $other = NetType::query()->create(['type_name' => 'Unqualified fixture type', 'unit_mfg_price' => '1.00']);
        $net = $other->getKey();
        $lines = [
            ['net_type_id' => $fixture['net']->getKey(), 'quantity' => 1],
            ['net_type_id' => $net, 'quantity' => 2],
        ];
    }
    if ($scenario === 'historical') {
        $cancelled = allocationHeader($worker, 1, StockStatus::Cancelled);
        DB::table('iomdms.stock_items')->insert(stockItemRow([...$fixture, 'stock' => $cancelled], 'RETAINED-NUMBER'));
    }
    $state = allocationSequenceState();
    $this->actingAs($fixture['supervisor'])->postJson('/__allocation_test/'.$fixture['stock']->getKey(), allocationBody($fixture, $lines))
        ->assertUnprocessable()->assertJsonValidationErrors(str_replace('{net}', $net, $key));
    expect(allocationSequenceState())->toBe($state)->and($fixture['stock']->items()->count())->toBe(0);
    if ($scenario === 'historical') {
        $this->assertDatabaseHas('iomdms.stock_items', ['unique_net_no' => 'RETAINED-NUMBER', 'applied_unit_price' => '31.25']);
    }
})->with([
    ['missing', 'qualification.{net}'], ['zero', 'capacity.{net}'], ['short', 'capacity.{net}'],
    ['extra overall', 'capacity.{net}'], ['one invalid type', 'qualification.{net}'],
    ['inactive', 'lines'], ['discontinued', 'lines'], ['unavailable', 'availability'], ['overall', 'availability'],
    ['conflict', 'availability'], ['duplicate', 'availability'], ['historical', 'historical_commitments'],
]);

test('pending or rejected unavailability is ignored', function (string $status) {
    $fixture = stockItemFixture();
    allocationRequest($fixture['worker']->user_id, 'unavailable', $status);
    $this->actingAs($fixture['supervisor'])->postJson('/__allocation_test/'.$fixture['stock']->getKey(), allocationBody($fixture))->assertCreated();
})->with(['pending', 'rejected']);

test('failure after the child insert rolls back the whole allocation and leaves a permitted numbering gap', function () {
    $fixture = stockItemFixture();
    $stock = $fixture['stock'];
    $before = allocationSequenceState();
    $inserted = false;
    DB::listen(function ($query) use (&$inserted): void {
        if (str_starts_with($query->sql, 'insert into "iomdms"."stock_items"')) {
            $inserted = true;
            throw new RuntimeException('Force a rollback after the item insert.');
        }
    });

    expect(fn () => stockItemGenerate($fixture))->toThrow(RuntimeException::class, 'Force a rollback')
        ->and($inserted)->toBeTrue()->and($stock->items()->count())->toBe(0)
        ->and($stock->refresh()->status)->toBe(StockStatus::Planned)
        ->and(allocationSequenceState()['last_value'])->toBe($before['last_value'] + ($before['is_called'] ? 3 : 2));
});

test('unavailable numbering returns a sanitized generation response', function () {
    $fixture = stockItemFixture();
    DB::statement('DROP SEQUENCE iomdms.stock_item_net_no_seq');
    $this->actingAs($fixture['supervisor'])->postJson('/__allocation_test/'.$fixture['stock']->getKey(), allocationBody($fixture))
        ->assertStatus(503)->assertJsonPath('status', 'generation_failed')
        ->assertJsonValidationErrors('generation')->assertDontSee('stock_item_net_no_seq');
    expect($fixture['stock']->items()->count())->toBe(0);
});

test('allocation rejects malformed or mismatched lines without issuing numbers', function (string $field, mixed $value, string $key) {
    $fixture = stockItemFixture();
    $body = allocationBody($fixture);
    if ($field === 'missing') {
        unset($body['lines']);
    } elseif ($field === 'duplicate') {
        $body['lines'][] = ['net_type_id' => $value ? strtoupper($fixture['net']->getKey()) : $fixture['net']->getKey(), 'quantity' => 1];
    } elseif ($field === 'lines' || $field === 'unique_net_no') {
        $body[$field] = $value;
    } else {
        $body['lines'][0][$field] = $value;
    }
    $state = allocationSequenceState();
    $this->actingAs($fixture['supervisor'])->postJson('/__allocation_test/'.$fixture['stock']->getKey(), $body)
        ->assertUnprocessable()->assertJsonValidationErrors($key);
    expect(allocationSequenceState())->toBe($state);
})->with([
    ['missing', null, 'lines'], ['lines', [], 'lines'],
    ['duplicate', false, 'lines.0.net_type_id'], ['duplicate', true, 'lines.0.net_type_id'],
    ['net_type_id', 'invalid', 'lines.0.net_type_id'], ['quantity', 0, 'lines.0.quantity'],
    ['quantity', -1, 'lines.0.quantity'], ['quantity', 1.5, 'lines.0.quantity'],
    ['quantity', '9223372036854775808', 'lines.0.quantity'], ['quantity', '3', 'lines.0.quantity'],
    ['quantity', 1001, 'lines.0.quantity'], ['quantity', 2, 'lines'], ['quantity', 4, 'lines'],
    ['applied_unit_price', '1.00', 'lines.0'], ['unique_net_no', 'OVERRIDE', 'payload'],
]);

test('allocation fails closed for authorization, eligibility, stale headers and the parent lifecycle', function (string $scenario, int $status, ?string $key) {
    if (in_array($scenario, ['conflicting zone', 'conflicting supervisor'], true)) {
        legacyAssignmentConflicts();
    }
    $fixture = stockItemFixture();
    $actor = $fixture['supervisor'];
    $stock = $fixture['stock'];
    $body = allocationBody($fixture);
    match ($scenario) {
        'guest' => $actor = null,
        'wrong role' => $actor = $fixture['manager'],
        'unverified' => $actor->forceFill(['email_verified_at' => null])->save(),
        'no profile' => $actor = User::factory()->create(['role' => UserRole::Supervisor]),
        'cross-zone' => $actor = stockItemFixture()['supervisor'],
        'unassigned' => DB::table('iomdms.supervisor_zone_assignments')->where('assignment_id', $fixture['assignment'])->update(['status' => 'ended']),
        'conflicting zone' => DB::table('iomdms.supervisor_zone_assignments')->where('assignment_id', stockItemFixture()['assignment'])->update(['zone_id' => $fixture['zone']]),
        'conflicting supervisor' => DB::table('iomdms.supervisor_zone_assignments')->where('assignment_id', stockItemFixture()['assignment'])->update(['supervisor_id' => $actor->user_id]),
        'partial week' => DB::table('iomdms.supervisor_zone_assignments')->where('assignment_id', $fixture['assignment'])->update(['effective_to' => '2026-12-09']),
        'past' => CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-14', Stock::BUSINESS_TIMEZONE)),
        'worker account' => $fixture['worker']->forceFill(['account_status' => 'deactivated'])->save(),
        'worker staff' => DB::table('iomdms.company_staff')->where('user_id', $fixture['worker']->user_id)->update(['onboarding_status' => 'pending', 'onboarding_completed_at' => null]),
        'supervisor account' => $actor->forceFill(['account_status' => 'deactivated'])->save(),
        'supervisor staff' => DB::table('iomdms.company_staff')->where('user_id', $actor->user_id)->update(['onboarding_status' => 'pending', 'onboarding_completed_at' => null]),
        'stale quantity' => $stock->update(['planned_quantity' => 4]),
        'stale week' => $stock->update(['week_start_date' => '2026-12-14']),
        'stale worker' => $stock->update(['outside_worker_id' => allocationAlternative($fixture, (string) Str::uuid())->user_id]),
        'populated' => DB::table('iomdms.stock_items')->insert(stockItemRow($fixture, 'ALREADY-ALLOCATED')),
        default => $stock->forceFill(['status' => $scenario])->save(),
    };
    if ($actor !== null) {
        $this->actingAs($actor);
    }
    $state = allocationSequenceState();
    $response = $this->postJson('/__allocation_test/'.$stock->getKey(), $body);
    $response->assertStatus($status);
    if ($key !== null) {
        $response->assertJsonValidationErrors($key);
    }
    expect(allocationSequenceState())->toBe($state);
})->with([
    ['guest', 401, null], ['wrong role', 403, null], ['unverified', 403, null], ['no profile', 403, null],
    ['cross-zone', 404, null], ['unassigned', 404, null], ['conflicting zone', 404, null], ['conflicting supervisor', 404, null],
    ['partial week', 422, 'stock'], ['past', 422, 'stock'], ['worker account', 422, 'stock'], ['worker staff', 422, 'stock'],
    ['supervisor account', 401, null], ['supervisor staff', 403, null],
    ['stale quantity', 409, 'stale_stock'], ['stale week', 409, 'stale_stock'], ['stale worker', 409, 'stale_stock'],
    ['cancelled', 422, 'stock'], ['in_progress', 422, 'stock'], ['completed', 422, 'stock'], ['populated', 409, 'already_allocated'],
]);

test('registered allocation and advice actions are unavailable by default', function () {
    expect(config('manufacturing.weekly_stock_allocation'))->toBeFalse();
    $fixture = stockItemFixture();
    $stock = $fixture['stock'];
    $this->actingAs($fixture['supervisor']);
    $this->getJson(route('supervisor.weekly-stock.allocation.show', $stock))->assertNotFound();
    $this->postJson(route('supervisor.weekly-stock.allocation.store', $stock), allocationBody($fixture))->assertNotFound();
    $this->postJson(route('supervisor.weekly-stock.allocation.alternatives', $stock), [
        'scope' => 'full_allocation', 'lines' => allocationBody($fixture)['lines'],
    ])->assertNotFound();
    expect($stock->items()->count())->toBe(0);
});

describe('allocation advisory snapshots', function () {
    beforeEach(fn () => DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ'));

    test('options expose counted completed and verified items, a fixed header and a validated return link', function () {
        $fixture = stockItemFixture(6);
        $stock = $fixture['stock'];
        $actor = $fixture['supervisor'];
        $net = $fixture['net']->getKey();
        $worker = $fixture['worker']->user_id;
        DB::table('iomdms.worker_qualifications')->where('outside_worker_id', $worker)->update(['weekly_capacity' => 7]);
        allocationRequest($worker, 'quantity_change', quantity: 6);
        foreach (['completed', 'verified'] as $status) {
            DB::table('iomdms.stock_items')->insert([
                ...stockItemRow($fixture, 'HIST-'.strtoupper($status)), 'status' => $status, 'progress_percent' => 100,
                'completed_at' => '2026-12-07 08:00:00+05:30',
                'verified_at' => $status === 'verified' ? '2026-12-07 08:05:00+05:30' : null,
                'verified_by' => $status === 'verified' ? $actor->user_id : null,
            ]);
        }
        $this->actingAs($actor)->getJson('/__allocation_test/'.$stock->getKey().'?return_page=4')
            ->assertOk()->assertJsonPath('stock.item_count', 2)->assertJsonPath('stock.outside_worker_id', $worker)
            ->assertJsonPath('stock.planned_quantity', 6)->assertJsonPath('eligibility.eligible', false)
            ->assertJsonPath('netTypes.0.net_type_id', $net)->assertJsonPath('netTypes.0.used', 2)
            ->assertJsonPath('netTypes.0.remaining', 5)->assertJsonPath('netTypes.0.unit_mfg_price', '120.50')
            ->assertJsonPath('availability.remainingOverall', 4)->assertJsonPath('maxPlannedQuantity', 1000)
            ->assertJsonPath('backUrl', route('supervisor.weekly-stock.index', ['page' => 4]));
        $this->getJson('/__allocation_test/'.$stock->getKey().'?return_page=0')->assertNotFound();
        $limits = app(StockAllocationValidator::class)->limits($worker, '2026-12-07');
        expect(app(StockAllocationValidator::class)->errors($limits, [$net => 5]))->toHaveKey('availability');
    });

    test('advice is zone-scoped, bounded and distinguishes single-type and full alternatives', function () {
        $fixture = stockItemFixture();
        $original = $fixture['stock'];
        $net = $fixture['net']->getKey();
        $otherType = NetType::query()->create(['type_name' => 'Other suggestion type', 'unit_mfg_price' => '2.00']);
        $ids = [];
        for ($i = 1; $i <= 18; $i++) {
            $ids[$i] = sprintf('00000000-0000-4000-8000-%012d', $i);
            $worker = allocationAlternative($fixture, $ids[$i]);
            if ($i !== 1) {
                stockItemQualify($worker->user_id, $net, match ($i) {
                    2 => 0, 3 => 1, default => 4
                });
            }
            if ($i !== 7) {
                stockItemQualify($worker->user_id, $otherType->getKey(), 2);
            }
        }
        allocationRequest($ids[4], 'unavailable');
        allocationRequest($ids[5], 'quantity_change', quantity: 1);
        $populated = allocationHeader($ids[6], 3);
        DB::table('iomdms.stock_items')->insert(stockItemRow([...$fixture, 'stock' => $populated], 'POPULATED-ADVICE'));
        $existing = allocationHeader($ids[8], 4);
        allocationHeader($ids[9], 3);
        $otherZone = stockItemFixture();
        stockItemQualify($otherZone['worker']->user_id, $net);
        $before = [Stock::count(), DB::table('iomdms.stock_items')->count(), allocationSequenceState()];
        $url = '/__allocation_test/'.$original->getKey().'/alternatives';
        $first = ['net_type_id' => $net, 'quantity' => 2];
        $this->actingAs($fixture['supervisor'])->postJson($url, ['scope' => 'single_type', 'lines' => [$first]])
            ->assertOk()->assertJsonPath('scope', 'single_type')
            ->assertJsonPath('workers.0.outside_worker_id', $ids[7])->assertJsonPath('workers.0.workflow', 'create_stock')
            ->assertJsonPath('workers.1.workflow', 'review_existing')
            ->assertJsonPath('workers.9.outside_worker_id', $ids[16])->assertJsonCount(10, 'workers');
        $this->postJson($url, ['scope' => 'full_allocation', 'lines' => [$first, ['net_type_id' => $otherType->getKey(), 'quantity' => 1]]])
            ->assertOk()->assertJsonPath('scope', 'full_allocation')
            ->assertJsonPath('workers.0.outside_worker_id', $ids[8])->assertJsonPath('workers.0.stock_id', $existing->getKey())
            ->assertJsonPath('workers.0.workflow', 'edit_existing')->assertJsonPath('workers.1.workflow', 'use_existing')
            ->assertJsonPath('workers.9.outside_worker_id', $ids[17])->assertJsonCount(10, 'workers');
        $this->postJson($url, ['scope' => 'full_allocation', 'lines' => [$first]])->assertUnprocessable();
        $this->actingAs($otherZone['supervisor'])->postJson($url, ['scope' => 'single_type', 'lines' => [$first]])->assertNotFound();
        expect([Stock::count(), DB::table('iomdms.stock_items')->count(), allocationSequenceState()])->toBe($before);
    });
});
