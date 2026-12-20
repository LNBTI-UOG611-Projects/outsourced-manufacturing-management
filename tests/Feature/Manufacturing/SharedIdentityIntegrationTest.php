<?php

use App\Distribution\RouteExecution;
use App\Manufacturing\WeeklyStockWorkforce;
use App\Models\Stock;
use App\UserRole;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/../../Support/RouteDeliveryFixtures.php';

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 09:00', Stock::BUSINESS_TIMEZONE));
});

afterEach(fn () => CarbonImmutable::setTestNow());

test('completed shared identities retain manufacturing and foundation workspaces', function () {
    DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $f = routeDeliveryFixture();
    foreach ([
        ['manager', 'manager.dashboard'], ['manager', 'manager.net-types.index'],
        ['supervisor', 'supervisor.dashboard'], ['supervisor', 'supervisor.weekly-stock.index'],
        ['worker', 'worker.weekly-stock.index'], ['driver', 'driver.routes.index'],
        ['driver', 'driver.stock-route.index'],
    ] as [$actor, $route]) {
        $this->actingAs($f[$actor])->get(route($route))->assertOk();
    }
});

test('allocation rejects incomplete shared worker identities without consuming numbers', function (string $missing) {
    $f = stockItemFixture();
    match ($missing) {
        'onboarding' => DB::table('iomdms.company_staff')->where('user_id', $f['worker']->user_id)
            ->update(['onboarding_status' => 'pending', 'onboarding_completed_at' => null]),
        'password' => $f['worker']->forceFill(['password_set_at' => null])->save(),
        'verification' => $f['worker']->forceFill(['email_verified_at' => null])->save(),
    };
    $sequence = DB::selectOne('SELECT last_value, is_called FROM iomdms.stock_item_net_no_seq');
    expect(app(WeeklyStockWorkforce::class)->eligibleWorkersInZone($f['zone'])->exists())->toBeFalse();
    expect(fn () => stockItemGenerate($f))->toThrow(ValidationException::class);
    expect(DB::selectOne('SELECT last_value, is_called FROM iomdms.stock_item_net_no_seq'))->toEqual($sequence);
    $this->assertDatabaseCount('iomdms.stock_items', 0);
})->with(['onboarding', 'password', 'verification']);

test('pending Supervisor onboarding redirects forms and denies allocation mutations', function () {
    $f = stockItemFixture();
    DB::table('iomdms.company_staff')->where('user_id', $f['supervisor']->user_id)
        ->update(['onboarding_status' => 'pending', 'onboarding_completed_at' => null]);
    $this->actingAs($f['supervisor'])->get(route('supervisor.weekly-stock.index'))
        ->assertRedirect(route('onboarding.show'));
    $this->postJson(route('supervisor.weekly-stock.store'), [])->assertForbidden();
    $this->assertDatabaseCount('iomdms.stocks', 1);
    $this->assertDatabaseCount('iomdms.stock_items', 0);
});

test('Driver route execution requires completed onboarding and an established password', function () {
    $f = routeDeliveryFixture();
    $execution = app(RouteExecution::class);
    expect($execution->activeStaff($f['driver']->user_id, UserRole::Driver))->toBeTrue();
    $f['driver']->forceFill(['password_set_at' => null])->save();
    expect($execution->activeStaff($f['driver']->user_id, UserRole::Driver))->toBeFalse();
    $f['driver']->forceFill(['password_set_at' => now()])->save();
    DB::table('iomdms.company_staff')->where('user_id', $f['driver']->user_id)
        ->update(['onboarding_status' => 'pending', 'onboarding_completed_at' => null]);
    expect($execution->activeStaff($f['driver']->user_id, UserRole::Driver))->toBeFalse();
});
