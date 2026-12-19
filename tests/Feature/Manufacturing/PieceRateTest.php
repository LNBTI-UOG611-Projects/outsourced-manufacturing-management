<?php

use App\Models\NetType;
use App\Models\Stock;
use App\Models\User;
use App\StockStatus;
use App\UserRole;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../../Support/StockItemFixtures.php';

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 09:00', Stock::BUSINESS_TIMEZONE));
    config(['manufacturing.weekly_stock_allocation' => true]);
});

afterEach(fn () => CarbonImmutable::setTestNow());

test('catalog history records establishment and successive exact revisions but omits equivalent and nonprice updates', function () {
    $f = stockItemFixture();
    $this->actingAs($f['manager'])->post(route('manager.net-types.store'), ['type_name' => 'Rate history net', 'unit_mfg_price' => '0'])->assertRedirect();
    $net = NetType::query()->where('type_name', 'Rate history net')->sole();
    $history = route('manager.net-types.rate-history', $net);
    $update = route('manager.net-types.update', $net);
    $this->getJson(route('manager.net-types.rate-history', $f['net']))->assertJsonCount(0, 'data');
    $this->getJson($history)->assertJsonPath('data.0.previous', null)->assertJsonPath('data.0.rate', '0.00')
        ->assertJsonPath('data.0.action', 'piece_rate_established');
    for ($i = 1; $i <= 21; $i++) {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 09:00', Stock::BUSINESS_TIMEZONE)->addMinutes($i));
        $this->patch($update, ['unit_mfg_price' => (string) $i, 'expected_unit_mfg_price' => (string) ($i - 1)])->assertSessionHasNoErrors();
    }
    $this->patch($update, ['unit_mfg_price' => '21.0', 'expected_unit_mfg_price' => '021.00'])->assertSessionHasNoErrors();
    $this->patch($update, ['type_name' => 'Rate history rename', 'status' => 'inactive'])->assertSessionHasNoErrors();
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 09:25', Stock::BUSINESS_TIMEZONE));
    $this->patch($update, ['unit_mfg_price' => '.25', 'expected_unit_mfg_price' => '21.00'])->assertSessionHasNoErrors();
    $this->getJson($history)->assertJsonCount(20, 'data')->assertJsonPath('data.0.previous', '21.00')
        ->assertJsonPath('data.0.rate', '0.25')->assertJsonPath('data.0.manager', $f['manager']->name);
    $this->getJson($history.'?page=2')->assertJsonCount(3, 'data')->assertJsonPath('data.2.previous', null);
    $this->getJson($history.'?page=0')->assertUnprocessable();
    $this->postJson($history)->assertMethodNotAllowed();
    $this->assertDatabaseCount('iomdms.audit_logs', 23);
    $latest = DB::table('iomdms.audit_logs')->where('entity_id', $net->getKey())->orderByDesc('timestamp')->firstOrFail();
    expect($latest->actor_user_id)->toBe($f['manager']->user_id)
        ->and(CarbonImmutable::parse($latest->timestamp)->equalTo(CarbonImmutable::now()))->toBeTrue();
});

test('manager rate preconditions and authorization apply to direct requests', function () {
    $f = stockItemFixture();
    $history = route('manager.net-types.rate-history', $f['net']);
    $update = route('manager.net-types.update', $f['net']);
    $payload = ['unit_mfg_price' => '150.00', 'expected_unit_mfg_price' => '120.50'];
    $this->getJson($history)->assertUnauthorized();
    foreach ([$f['supervisor'], $f['worker'], User::factory()->create(['role' => UserRole::Admin]), User::factory()->create(['role' => UserRole::Driver])] as $actor) {
        $this->actingAs($actor)->getJson($history)->assertForbidden();
        $this->patchJson($update, $payload)->assertForbidden();
    }
    $unverified = User::factory()->create(['role' => UserRole::Manager, 'email_verified_at' => null]);
    $this->actingAs($unverified)->getJson($history)->assertForbidden();
    $deactivated = User::factory()->create(['role' => UserRole::Manager, 'account_status' => 'deactivated']);
    $this->actingAs($deactivated)->getJson($history)->assertUnauthorized();
    $this->actingAs($f['manager'])->patchJson($update, ['unit_mfg_price' => '150.00'])->assertUnprocessable()->assertJsonValidationErrors('expected_unit_mfg_price');
    $this->patchJson($update, [...$payload, 'expected_unit_mfg_price' => '1.00'])->assertUnprocessable()->assertJsonValidationErrors('expected_unit_mfg_price');
    $this->patchJson($update, $payload)->assertRedirect();
    $this->assertDatabaseCount('iomdms.audit_logs', 1);
});

test('a controlled PostgreSQL audit insert failure rolls back all catalog fields', function () {
    $f = stockItemFixture();
    DB::statement("ALTER TABLE iomdms.audit_logs ADD CONSTRAINT test_rate_audit_failure CHECK (action <> 'piece_rate_revised')");
    $this->actingAs($f['manager'])->patchJson(route('manager.net-types.update', $f['net']), [
        'type_name' => 'Rolled back name', 'status' => 'inactive', 'unit_mfg_price' => '150.00', 'expected_unit_mfg_price' => '120.50',
    ])->assertUnprocessable()->assertJsonPath('errors.unit_mfg_price.0', 'The rate could not be recorded. No catalog changes were saved.');
    expect($f['net']->refresh()->unit_mfg_price)->toBe('120.50')
        ->and($f['net']->status->value)->toBe('active')->and($f['net']->type_name)->not->toBe('Rolled back name');
    $this->assertDatabaseCount('iomdms.audit_logs', 0);
});

test('one changed rate rejects a mixed allocation before sequence use and explicit review snapshots the new exact price', function () {
    $f = stockItemFixture(2);
    $stock = $f['stock'];
    $other = NetType::query()->create(['type_name' => 'Original rate companion net', 'unit_mfg_price' => '0']);
    stockItemQualify($f['worker']->user_id, $other->getKey());
    stockItemGenerate($f, [['net_type_id' => $f['net']->getKey(), 'quantity' => 2]]);
    $before = $stock->items()->orderBy('item_id')->get()->toArray();
    $empty = $f['worker']->user_id;
    $next = new Stock(['outside_worker_id' => $empty, 'week_start_date' => '2026-12-14', 'planned_quantity' => 2]);
    $next->status = StockStatus::Planned;
    $next->save();
    $next->refresh();
    $header = $next->getAttributes();
    $netId = $f['net']->getKey();
    $otherId = $other->getKey();
    $form = [
        'expected' => stockItemExpected($next),
        'lines' => [['net_type_id' => $netId, 'quantity' => 1], ['net_type_id' => $otherId, 'quantity' => 1]],
        'expected_rates' => [$netId => '120.50', $otherId => '0.00'],
    ];
    $this->actingAs($f['manager'])->patchJson(route('manager.net-types.update', $f['net']), [
        'unit_mfg_price' => '150.00', 'expected_unit_mfg_price' => '120.50',
    ])->assertRedirect();
    $sequence = DB::selectOne('SELECT last_value, is_called FROM iomdms.stock_item_net_no_seq');
    $url = route('supervisor.weekly-stock.allocation.store', $next);
    $this->actingAs($f['supervisor'])->postJson($url, $form)->assertConflict()->assertJsonPath('status', 'stale_rates');
    $missing = $form;
    unset($missing['expected_rates']);
    $this->postJson($url, $missing)->assertUnprocessable()->assertJsonValidationErrors('expected_rates');
    $this->postJson($url, [...$form, 'expected_rates' => [$netId => '150.001', $otherId => '0']])->assertUnprocessable()->assertJsonValidationErrors('expected_rates.'.$netId);
    $this->postJson($url, [...$form, 'expected_rates' => [$netId => '150.00']])->assertUnprocessable()->assertJsonValidationErrors('expected_rates');
    expect($next->items()->count())->toBe(0)
        ->and($next->refresh()->getAttributes())->toBe($header)
        ->and((array) DB::selectOne('SELECT last_value, is_called FROM iomdms.stock_item_net_no_seq'))->toBe((array) $sequence);
    $form['expected_rates'][$netId] = '150.0';
    $this->postJson($url, $form)->assertCreated();
    expect($next->items()->pluck('applied_unit_price', 'net_type_id')->all())->toMatchArray([$netId => '150.00', $otherId => '0.00'])
        ->and($stock->items()->orderBy('item_id')->get()->toArray())->toBe($before);
    $this->assertDatabaseCount('iomdms.monthly_earnings', 0);
    $this->assertDatabaseCount('iomdms.payments', 0);
});
