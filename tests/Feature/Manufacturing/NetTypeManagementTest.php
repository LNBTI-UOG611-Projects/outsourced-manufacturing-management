<?php

use App\Models\NetType;
use App\Models\User;
use App\NetTypeStatus;
use App\UserRole;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->manager = completedStaffTestUser('manager');
    $this->netType = NetType::query()->create([
        'type_name' => 'Standard cargo net',
        'unit_mfg_price' => '125.50',
    ]);
});

test('managers see a sorted catalog with decimal prices', function () {
    NetType::query()->create(['type_name' => 'heavy duty', 'unit_mfg_price' => '200']);

    $this->actingAs($this->manager)
        ->get(route('manager.net-types.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('manager/net-types/index')
            ->where('search', '')
            ->has('netTypes.data', 2)
            ->where('netTypes.data.0.type_name', 'heavy duty')
            ->where('netTypes.data.0.unit_mfg_price', '200.00')
            ->where('netTypes.data.1.net_type_id', $this->netType->net_type_id)
            ->where('netTypes.data.1.unit_mfg_price', '125.50'));
});

test('managers can search by a case-insensitive substring', function () {
    NetType::query()->create(['type_name' => 'Heavy duty', 'unit_mfg_price' => '200']);

    $this->actingAs($this->manager)
        ->get(route('manager.net-types.index', ['search' => ' CARGO ']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('search', 'CARGO')
            ->has('netTypes.data', 1)
            ->where('netTypes.data.0.net_type_id', $this->netType->net_type_id));
});

test('search treats PostgreSQL pattern characters as literal text', function () {
    $literal = NetType::query()->create(['type_name' => 'Special !%_ net', 'unit_mfg_price' => '200']);

    $this->actingAs($this->manager)
        ->get(route('manager.net-types.index', ['search' => '!%_']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('netTypes.data', 1)
            ->where('netTypes.data.0.net_type_id', $literal->net_type_id));

    $this->get(route('manager.net-types.index', ['search' => 'nonexistent']))
        ->assertInertia(fn (Assert $page) => $page->has('netTypes.data', 0));
});

test('catalog pagination retains the active search', function () {
    foreach (range(1, 21) as $number) {
        NetType::query()->create([
            'type_name' => sprintf('Special net %02d', $number),
            'unit_mfg_price' => '100',
        ]);
    }

    $this->actingAs($this->manager)
        ->get(route('manager.net-types.index', ['search' => 'special']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('netTypes.data', 20)
            ->where('netTypes.next_page_url', route('manager.net-types.index', ['search' => 'special', 'page' => 2])));

    $this->get(route('manager.net-types.index', ['search' => 'special', 'page' => 2]))
        ->assertInertia(fn (Assert $page) => $page
            ->has('netTypes.data', 1)
            ->where('netTypes.data.0.type_name', 'Special net 21'));
});

test('managers create a net type with a generated UUID and preserve decimal precision', function (string $input, string $stored) {
    $this->actingAs($this->manager)
        ->post(route('manager.net-types.store'), [
            'net_type_id' => $this->netType->net_type_id,
            'type_name' => '  Heavy duty  ',
            'status' => 'discontinued',
            'unit_mfg_price' => $input,
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('manager.net-types.index'));

    $created = NetType::query()->where('type_name', 'Heavy duty')->sole();

    expect(Str::isUuid($created->net_type_id))->toBeTrue()
        ->and($created->net_type_id)->not->toBe($this->netType->net_type_id)
        ->and($created->unit_mfg_price)->toBe($stored)
        ->and($created->status)->toBe(NetTypeStatus::Active);
})->with([
    'zero' => ['0', '0.00'],
    'one decimal place' => ['100.5', '100.50'],
    'two decimal places' => ['125.75', '125.75'],
    'fraction only' => ['.25', '0.25'],
    'maximum' => ['9999999999.99', '9999999999.99'],
]);

test('managers can update their selected net type without a false duplicate match', function () {
    $this->actingAs($this->manager)
        ->patch(route('manager.net-types.update', $this->netType), [
            'type_name' => 'STANDARD Cargo Net',
            'unit_mfg_price' => '126.25',
            'expected_unit_mfg_price' => '125.50',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('manager.net-types.index'));

    $netType = $this->netType->refresh();
    expect($netType->type_name)->toBe('STANDARD Cargo Net')
        ->and($netType->unit_mfg_price)->toBe('126.25');
});

test('name and price can be edited independently without overwriting the other field', function () {
    $endpoint = route('manager.net-types.update', $this->netType);
    $this->actingAs($this->manager)
        ->patch($endpoint, ['unit_mfg_price' => '152.75', 'expected_unit_mfg_price' => '125.50'])
        ->assertSessionHasNoErrors();

    expect($this->netType->refresh()->type_name)->toBe('Standard cargo net')
        ->and($this->netType->unit_mfg_price)->toBe('152.75');

    $this->patch($endpoint, ['type_name' => 'Revised cargo net'])
        ->assertSessionHasNoErrors();

    expect($this->netType->refresh()->type_name)->toBe('Revised cargo net')
        ->and($this->netType->unit_mfg_price)->toBe('152.75');
});

test('editing needs at least one field and rejects a blank supplied field', function () {
    $endpoint = route('manager.net-types.update', $this->netType);
    $this->actingAs($this->manager)
        ->patchJson($endpoint)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['type_name', 'unit_mfg_price']);

    $this->patchJson($endpoint, ['type_name' => '', 'unit_mfg_price' => '130'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('type_name');

    expect($this->netType->refresh()->unit_mfg_price)->toBe('125.50');
});

test('case-insensitive duplicates are rejected on creation and when renaming another net type', function () {
    $other = NetType::query()->create(['type_name' => 'Heavy duty', 'unit_mfg_price' => '200']);
    $duplicate = ['type_name' => ' STANDARD CARGO net ', 'unit_mfg_price' => '225'];

    $this->actingAs($this->manager)
        ->post(route('manager.net-types.store'), $duplicate)
        ->assertSessionHasErrors('type_name');

    $this->patch(route('manager.net-types.update', $other), $duplicate + ['expected_unit_mfg_price' => '200.00'])
        ->assertSessionHasErrors('type_name');

    expect(NetType::query()->count())->toBe(2)
        ->and($other->refresh()->type_name)->toBe('Heavy duty')
        ->and($other->unit_mfg_price)->toBe('200.00');
});

test('create and update reject invalid fields without persisting changes', function (string $field, mixed $value) {
    $input = ['type_name' => 'Heavy duty', 'unit_mfg_price' => '210.00'];
    $input[$field] = $value;

    $this->actingAs($this->manager)
        ->post(route('manager.net-types.store'), $input)
        ->assertSessionHasErrors($field);

    $this->patch(route('manager.net-types.update', $this->netType), $input + ['expected_unit_mfg_price' => '125.50'])
        ->assertSessionHasErrors($field);

    expect(NetType::query()->count())->toBe(1)
        ->and($this->netType->refresh()->type_name)->toBe('Standard cargo net')
        ->and($this->netType->unit_mfg_price)->toBe('125.50');
})->with([
    'blank name' => ['type_name', '  '],
    'missing name' => ['type_name', null],
    'overlong name' => ['type_name', str_repeat('n', 151)],
    'name list' => ['type_name', ['Heavy duty']],
    'embedded null' => ['type_name', "Bad\0name"],
    'missing price' => ['unit_mfg_price', null],
    'negative price' => ['unit_mfg_price', '-1'],
    'excess decimals' => ['unit_mfg_price', '10.001'],
    'out of range price' => ['unit_mfg_price', '10000000000'],
    'scientific notation' => ['unit_mfg_price', '1e2'],
    'comma separated price' => ['unit_mfg_price', '1,000.00'],
    'price list' => ['unit_mfg_price', ['210']],
]);

test('a negative unit price explains why it is rejected', function () {
    $this->actingAs($this->manager)
        ->patchJson(route('manager.net-types.update', $this->netType), ['unit_mfg_price' => '-1'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.unit_mfg_price.0', 'Price cannot be negative.');
});

test('price and status changes leave allocations, stock item prices and qualifications intact', function () {
    $worker = User::factory()->create();
    $zoneId = (string) Str::uuid();
    $stockId = (string) Str::uuid();
    $itemId = (string) Str::uuid();
    $qualificationId = (string) Str::uuid();

    DB::table('iomdms.zones')->insert(['zone_id' => $zoneId, 'zone_name' => 'North', 'delivery_day' => 1]);
    DB::table('iomdms.company_staff')->insert(['user_id' => $worker->user_id, 'employee_code' => 'WORKER-001', 'onboarding_status' => 'completed', 'onboarding_completed_at' => now()]);
    DB::table('iomdms.outside_workers')->insert(['user_id' => $worker->user_id, 'zone_id' => $zoneId, 'address' => 'Worker address']);
    DB::table('iomdms.worker_qualifications')->insert([
        'qualification_id' => $qualificationId,
        'outside_worker_id' => $worker->user_id,
        'net_type_id' => $this->netType->net_type_id,
        'weekly_capacity' => 10,
    ]);
    DB::table('iomdms.stocks')->insert([
        'stock_id' => $stockId,
        'outside_worker_id' => $worker->user_id,
        'week_start_date' => '2026-11-30',
        'planned_quantity' => 1,
        'status' => 'planned',
    ]);
    DB::table('iomdms.stock_items')->insert([
        'item_id' => $itemId,
        'stock_id' => $stockId,
        'net_type_id' => $this->netType->net_type_id,
        'unique_net_no' => 'NET-001',
        'applied_unit_price' => '125.50',
    ]);

    $this->actingAs($this->manager)
        ->patch(route('manager.net-types.update', $this->netType), [
            'type_name' => 'Standard cargo net',
            'unit_mfg_price' => '150.00',
            'expected_unit_mfg_price' => '125.50',
            'applied_unit_price' => '150.00',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('manager.net-types.index'));

    $this->patch(route('manager.net-types.status.update', $this->netType), ['status' => 'inactive'])
        ->assertSessionHasNoErrors();
    $this->patch(route('manager.net-types.status.update', $this->netType), ['status' => 'discontinued'])
        ->assertSessionHasNoErrors();

    expect($this->netType->refresh()->unit_mfg_price)->toBe('150.00')
        ->and($this->netType->status)->toBe(NetTypeStatus::Discontinued);
    $this->assertDatabaseHas('iomdms.stocks', ['stock_id' => $stockId, 'status' => 'planned']);

    $this->assertDatabaseHas('iomdms.stock_items', [
        'item_id' => $itemId,
        'net_type_id' => $this->netType->net_type_id,
        'applied_unit_price' => '125.50',
    ]);
    $this->assertDatabaseHas('iomdms.worker_qualifications', [
        'qualification_id' => $qualificationId,
        'net_type_id' => $this->netType->net_type_id,
        'weekly_capacity' => 10,
    ]);
});

test('guests and unverified managers cannot read or write the catalog', function (bool $signedIn) {
    if ($signedIn) {
        $this->actingAs(User::factory()->unverified()->create(['role' => UserRole::Manager]));
    }

    $destination = route($signedIn ? 'verification.notice' : 'login');
    $input = ['type_name' => 'Heavy duty', 'unit_mfg_price' => '210.00'];

    $this->get(route('manager.net-types.index'))->assertRedirect($destination);
    $this->post(route('manager.net-types.store'), $input)->assertRedirect($destination);
    $this->patch(route('manager.net-types.update', $this->netType), $input)->assertRedirect($destination);
    $this->patch(route('manager.net-types.status.update', $this->netType), ['status' => 'inactive'])->assertRedirect($destination);

    expect(NetType::query()->count())->toBe(1)
        ->and($this->netType->refresh()->unit_mfg_price)->toBe('125.50');
})->with(['guest' => false, 'unverified manager' => true]);

test('other verified roles cannot read or write the catalog', function (UserRole $role) {
    $this->actingAs(User::factory()->create(['role' => $role]));
    $input = ['type_name' => 'Heavy duty', 'unit_mfg_price' => '210.00'];

    $this->get(route('manager.net-types.index'))->assertForbidden();
    $this->post(route('manager.net-types.store'), $input)->assertForbidden();
    $this->patch(route('manager.net-types.update', $this->netType), $input)->assertForbidden();
    $this->patch(route('manager.net-types.status.update', $this->netType), ['status' => 'inactive'])->assertForbidden();

    expect(NetType::query()->count())->toBe(1)
        ->and($this->netType->refresh()->unit_mfg_price)->toBe('125.50');
})->with([UserRole::Admin, UserRole::Supervisor, UserRole::Driver, UserRole::Worker]);

test('managers cannot update a missing or malformed net type UUID', function (string $id) {
    $this->actingAs($this->manager)
        ->patch(route('manager.net-types.update', $id), [
            'type_name' => 'Heavy duty',
            'unit_mfg_price' => '210.00',
        ])
        ->assertNotFound();
})->with(['11111111-1111-4111-8111-111111111111', 'not-a-uuid']);

test('managers can change status through each allowed transition', function (NetTypeStatus $before, NetTypeStatus $after) {
    $this->netType->forceFill(['status' => $before])->save();
    $catalog = route('manager.net-types.index', ['status' => $before->value]);

    $this->actingAs($this->manager)
        ->from($catalog)
        ->patch(route('manager.net-types.status.update', $this->netType), [
            'status' => $after->value,
            'unit_mfg_price' => '0',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect($catalog);

    expect($this->netType->refresh()->status)->toBe($after)
        ->and($this->netType->unit_mfg_price)->toBe('125.50');
})->with([
    'deactivate' => [NetTypeStatus::Active, NetTypeStatus::Inactive],
    'reactivate' => [NetTypeStatus::Inactive, NetTypeStatus::Active],
    'discontinue active' => [NetTypeStatus::Active, NetTypeStatus::Discontinued],
    'discontinue inactive' => [NetTypeStatus::Inactive, NetTypeStatus::Discontinued],
]);

test('status changes reject unknown values and unavailable transitions', function (NetTypeStatus $before, mixed $target) {
    $this->netType->forceFill(['status' => $before])->save();

    $this->actingAs($this->manager)
        ->patchJson(route('manager.net-types.status.update', $this->netType), ['status' => $target])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('status');

    expect($this->netType->refresh()->status)->toBe($before);
})->with([
    'unknown status' => [NetTypeStatus::Active, 'deleted'],
    'invalid payload' => [NetTypeStatus::Active, ['inactive']],
    'missing status' => [NetTypeStatus::Active, null],
    'already active' => [NetTypeStatus::Active, 'active'],
    'already inactive' => [NetTypeStatus::Inactive, 'inactive'],
    'already discontinued' => [NetTypeStatus::Discontinued, 'discontinued'],
    'cannot reactivate discontinued' => [NetTypeStatus::Discontinued, 'active'],
    'cannot deactivate discontinued' => [NetTypeStatus::Discontinued, 'inactive'],
]);

test('status filtering combines with search and keeps discontinued types visible', function (?NetTypeStatus $filter, int $count) {
    foreach ([NetTypeStatus::Inactive, NetTypeStatus::Discontinued] as $status) {
        $netType = new NetType(['type_name' => $status->value.' cargo net', 'unit_mfg_price' => '150']);
        $netType->status = $status;
        $netType->save();
    }
    NetType::query()->create(['type_name' => 'Equipment net', 'unit_mfg_price' => '200']);

    $response = $this->actingAs($this->manager)
        ->get(route('manager.net-types.index', ['search' => 'cargo', 'status' => $filter?->value]));

    $response->assertInertia(fn (Assert $page) => $page
        ->where('status', $filter?->value)
        ->where('search', 'cargo')
        ->has('netTypes.data', $count)
        ->where('netTypes.data.0.status', $filter?->value ?? 'discontinued'));
})->with([
    'all' => [null, 3],
    'active' => [NetTypeStatus::Active, 1],
    'inactive' => [NetTypeStatus::Inactive, 1],
    'discontinued' => [NetTypeStatus::Discontinued, 1],
]);

test('one edit can save the name, price and status together', function () {
    $this->actingAs($this->manager)
        ->patch(route('manager.net-types.update', $this->netType), [
            'type_name' => 'Revised cargo net',
            'unit_mfg_price' => '210.00',
            'status' => 'inactive',
            'expected_unit_mfg_price' => '125.50',
        ])
        ->assertSessionHasNoErrors();

    expect($this->netType->refresh()->type_name)->toBe('Revised cargo net')
        ->and($this->netType->unit_mfg_price)->toBe('210.00')
        ->and($this->netType->status)->toBe(NetTypeStatus::Inactive);
});

test('normal editing cannot bypass lifecycle transitions and permanent deletion is unavailable', function () {
    $this->netType->forceFill(['status' => NetTypeStatus::Discontinued])->save();
    $endpoint = route('manager.net-types.update', $this->netType);

    $this->actingAs($this->manager)
        ->patchJson($endpoint, [
            'type_name' => 'Historical cargo net',
            'unit_mfg_price' => '130.00',
            'status' => 'active',
            'expected_unit_mfg_price' => '125.50',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('status');

    expect($this->netType->refresh()->status)->toBe(NetTypeStatus::Discontinued)
        ->and($this->netType->type_name)->toBe('Standard cargo net')
        ->and($this->netType->unit_mfg_price)->toBe('125.50');

    $this->patch($endpoint, ['type_name' => 'Historical cargo net'])
        ->assertSessionHasNoErrors();

    $this->delete($endpoint)->assertMethodNotAllowed();
    $this->delete(route('manager.net-types.status.update', $this->netType))->assertMethodNotAllowed();

    expect($this->netType->refresh()->status)->toBe(NetTypeStatus::Discontinued)
        ->and($this->netType->type_name)->toBe('Historical cargo net');
});

test('fresh SQL and the targeted migration preserve the same column and constraints', function (bool $legacy) {
    $migration = require database_path('migrations/2026_12_04_000000_add_status_to_net_types_table.php');

    if ($legacy) {
        DB::statement('ALTER TABLE iomdms.net_types DROP COLUMN status');
    } else {
        $this->netType->forceFill(['status' => NetTypeStatus::Inactive])->save();
    }

    $migration->up();
    $migration->up();

    $netType = $this->netType->refresh();
    expect($netType->status)->toBe($legacy ? NetTypeStatus::Active : NetTypeStatus::Inactive)
        ->and($netType->type_name)->toBe('Standard cargo net')
        ->and($netType->unit_mfg_price)->toBe('125.50');

    $row = DB::selectOne("SELECT character_maximum_length, is_nullable, column_default FROM information_schema.columns WHERE table_schema = 'iomdms' AND table_name = 'net_types' AND column_name = 'status'");
    expect($row->character_maximum_length)->toBe(20)
        ->and($row->is_nullable)->toBe('NO')
        ->and($row->column_default)->toContain("'active'");

    expect(fn () => DB::transaction(fn () => DB::table('iomdms.net_types')
        ->where('net_type_id', $netType->net_type_id)
        ->update(['status' => 'deleted'])))
        ->toThrow(QueryException::class, 'ck_net_types_status');
})->with(['fresh' => false, 'legacy' => true]);
