<?php

use App\Manufacturing\GenerateStockItems;
use App\Manufacturing\NetNumberGenerator;
use App\Models\NetType;
use App\Models\Stock;
use App\Models\User;
use App\NetTypeStatus;
use App\StockItemStatus;
use App\StockStatus;
use App\UserRole;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use PgSql\Connection;
use PgSql\Result;
use Symfony\Component\HttpKernel\Exception\HttpException;

function stockItemFixture(int $quantity = 3): array
{
    $createStaff = function (UserRole $role): User {
        $account = User::factory()->create(['role' => $role]);
        DB::table('iomdms.company_staff')->insert(['user_id' => $account->user_id, 'employee_code' => 'I-'.Str::uuid(), 'status' => 'active']);

        return $account;
    };

    $manager = $createStaff(UserRole::Manager);
    $supervisor = $createStaff(UserRole::Supervisor);
    $worker = $createStaff(UserRole::Worker);
    DB::table('iomdms.managers')->insert(['user_id' => $manager->user_id]);
    DB::table('iomdms.supervisors')->insert(['user_id' => $supervisor->user_id]);
    $zone = DB::table('iomdms.zones')->insertGetId(['zone_name' => 'Item Fixture Zone', 'delivery_day' => 2], 'zone_id');
    DB::table('iomdms.outside_workers')->insert(['user_id' => $worker->user_id, 'zone_id' => $zone, 'address' => 'Synthetic fixture']);
    $assignment = DB::table('iomdms.supervisor_zone_assignments')->insertGetId([
        'manager_id' => $manager->user_id, 'supervisor_id' => $supervisor->user_id,
        'zone_id' => $zone, 'effective_from' => '2026-11-30', 'status' => 'active',
    ], 'assignment_id');
    $stock = new Stock(['outside_worker_id' => $worker->user_id, 'week_start_date' => '2026-12-07', 'planned_quantity' => $quantity]);
    $stock->status = StockStatus::Planned;
    $stock->save();
    $net = NetType::query()->create(['type_name' => 'Item fixture '.Str::uuid(), 'unit_mfg_price' => '120.50']);

    return compact('manager', 'supervisor', 'worker', 'zone', 'assignment', 'stock', 'net');
}

function stockItemExpected(Stock $stock): array
{
    return [
        'outside_worker_id' => $stock->outside_worker_id,
        'week_start_date' => $stock->getRawOriginal('week_start_date'),
        'planned_quantity' => $stock->getRawOriginal('planned_quantity'),
    ];
}

function stockItemRow(array $fixture, string $number): array
{
    return [
        'stock_id' => $fixture['stock']->getKey(), 'net_type_id' => $fixture['net']->getKey(),
        'unique_net_no' => $number, 'applied_unit_price' => '31.25',
    ];
}

function stockItemGenerate(array $fixture, ?array $lines = null, ?Closure $validation = null, ?array $expected = null): void
{
    app(GenerateStockItems::class)->generate(
        $fixture['supervisor'], $fixture['stock']->getKey(), $expected ?? stockItemExpected($fixture['stock']),
        $lines ?? [['net_type_id' => $fixture['net']->getKey(), 'quantity' => 3]],
        $validation ?? static function (): void {
            // Synthetic fixture authorization. SCRUM-30 has no production caller.
        },
    );
}

beforeEach(function () {
    DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-06 10:00:00', Stock::BUSINESS_TIMEZONE));
    $this->fixture = stockItemFixture();
});

afterEach(fn () => CarbonImmutable::setTestNow());

test('one-shot generation stores UUID relationships, multiple rates and exact original workflow state', function () {
    $fixture = $this->fixture;
    $second = NetType::query()->create(['type_name' => 'Second type', 'unit_mfg_price' => '0.10']);
    $checked = false;
    stockItemGenerate($fixture, [
        ['net_type_id' => $fixture['net']->getKey(), 'quantity' => 2],
        ['net_type_id' => $second->getKey(), 'quantity' => 1],
    ], function (Stock $stock, array $quantities) use ($fixture, $second, &$checked): void {
        expect(DB::transactionLevel())->toBeGreaterThan(1)
            ->and($stock->items()->count())->toBe(0)
            ->and($quantities)->toBe([$fixture['net']->getKey() => 2, $second->getKey() => 1]);
        $checked = true;
    });

    $items = $fixture['stock']->items()->orderBy('unique_net_no')->get();
    expect($checked)->toBeTrue()
        ->and($items)->toHaveCount(3)
        ->and($items->pluck('applied_unit_price')->all())->toBe(['120.50', '120.50', '0.10'])
        ->and($fixture['stock']->refresh()->status)->toBe(StockStatus::Planned);
    foreach ($items as $item) {
        expect(Str::isUuid($item->getKey()))->toBeTrue()
            ->and($item->stock->is($fixture['stock']))->toBeTrue()
            ->and($item->netType->getKey())->toBe($item->net_type_id)
            ->and($item->status)->toBe(StockItemStatus::Planned)
            ->and($item->progress_percent)->toBe(0)
            ->and([$item->completed_at, $item->verified_at, $item->verified_by, $item->monthly_earning_id])->toBe([null, null, null, null]);
    }
    $fixture['net']->update(['unit_mfg_price' => '999.99']);
    expect($items[0]->refresh()->applied_unit_price)->toBe('120.50');
    expect(fn () => stockItemGenerate($fixture))->toThrow(ValidationException::class, 'no existing items');
    $this->assertDatabaseCount('iomdms.stocks', 1);
});

test('invalid generation lines leave the parent empty', function (string $variant, mixed $quantity) {
    $id = $this->fixture['net']->getKey();
    $line = ['net_type_id' => $id, 'quantity' => $quantity];
    $lines = match ($variant) {
        'price' => [[...$line, 'applied_unit_price' => '10.00']],
        'number' => [[...$line, 'unique_net_no' => 'NET-000001']],
        'duplicate' => [$line, ['net_type_id' => strtoupper($id), 'quantity' => 2]],
        default => [$line],
    };
    expect(fn () => stockItemGenerate($this->fixture, $lines))->toThrow(ValidationException::class);
    $this->assertDatabaseCount('iomdms.stock_items', 0);
})->with([
    'partial' => ['quantity', 2], 'excess' => ['quantity', 4], 'zero' => ['quantity', 0],
    'negative' => ['quantity', -1], 'fractional' => ['quantity', 1.5], 'numeric string' => ['quantity', '3'],
    'overflow' => ['quantity', PHP_INT_MAX], 'duplicate type' => ['duplicate', 1],
    'submitted price' => ['price', 3], 'submitted number' => ['number', 3],
]);

test('generation rejects a non-planned parent or non-active catalog entry', function (string $field, string $status) {
    if ($field === 'stock') {
        $this->fixture['stock']->forceFill(['status' => $status])->save();
    } else {
        $this->fixture['net']->forceFill(['status' => $status])->save();
    }
    expect(fn () => stockItemGenerate($this->fixture))->toThrow(ValidationException::class);
    $this->assertDatabaseCount('iomdms.stock_items', 0);
})->with([
    'in progress' => ['stock', 'in_progress'], 'completed' => ['stock', 'completed'],
    'cancelled' => ['stock', 'cancelled'], 'inactive' => ['net', 'inactive'],
    'discontinued' => ['net', 'discontinued'],
]);

test('generation rejects stale headers, incomplete assignments and inactive workers', function () {
    $fixture = $this->fixture;
    expect(fn () => stockItemGenerate($fixture, expected: [...stockItemExpected($fixture['stock']), 'planned_quantity' => 4]))
        ->toThrow(ValidationException::class, 'weekly Stock changed');
    DB::table('iomdms.supervisor_zone_assignments')->where('assignment_id', $fixture['assignment'])->update(['effective_to' => '2026-12-09']);
    expect(fn () => stockItemGenerate($fixture))->toThrow(ValidationException::class, 'production week covered');
    DB::table('iomdms.company_staff')->where('user_id', $fixture['worker']->user_id)->update(['status' => 'inactive']);
    expect(fn () => stockItemGenerate($fixture))->toThrow(ValidationException::class, 'no longer eligible');
    $this->assertDatabaseCount('iomdms.stock_items', 0);
});

test('generation fails without authorization or when allocation validation rejects', function () {
    $fixture = $this->fixture;
    expect(fn () => stockItemGenerate([...$fixture, 'supervisor' => $fixture['manager']]))->toThrow(HttpException::class);
    expect(fn () => stockItemGenerate($fixture, validation: static fn () => throw ValidationException::withMessages(['lines' => 'Allocation denied by caller.'])))
        ->toThrow(ValidationException::class, 'Allocation denied by caller.');
    $this->assertDatabaseCount('iomdms.stock_items', 0);
});

test('sql rejects a duplicate globally and a generated collision rolls back the whole batch without rewind', function () {
    $fixture = $this->fixture;
    $other = stockItemFixture();
    $sequence = app(NetNumberGenerator::class);
    $current = (int) substr($sequence->issue(1)[0], 4);
    $collision = 'NET-'.str_pad((string) ($current + 2), 6, '0', STR_PAD_LEFT);
    DB::table('iomdms.stock_items')->insert(stockItemRow($other, $collision));

    expect(fn () => DB::transaction(fn () => DB::table('iomdms.stock_items')->insert(stockItemRow($fixture, $collision))))
        ->toThrow(UniqueConstraintViolationException::class, 'stock_items_unique_net_no_key');
    expect(fn () => stockItemGenerate($fixture))->toThrow(ValidationException::class, 'sequence conflicts');
    expect($fixture['stock']->items()->count())->toBe(0)
        ->and((int) substr($sequence->issue(1)[0], 4))->toBe($current + 4);
    $this->assertDatabaseCount('iomdms.stock_items', 1);
});

test('the guarded fresh schema has a valid sequence and issuance is consecutive across a rolled-back savepoint', function () {
    $migration = require database_path('migrations/2026_12_06_000001_create_stock_item_net_no_sequence.php');
    $sequence = app(NetNumberGenerator::class);
    $pair = $sequence->issue(2);
    $previous = (int) substr($pair[0], 4);
    expect($pair[0])->toMatch('/^NET-\d{6,}$/')
        ->and((int) substr($pair[1], 4))->toBe($previous + 1);
    expect(fn () => DB::transaction(function () use ($sequence): void {
        $sequence->issue(1);
        throw new RuntimeException('Fail after reserving number.');
    }))->toThrow(RuntimeException::class, 'Fail after reserving number.');
    $migration->up();
    expect((int) substr($sequence->issue(1)[0], 4))->toBe($previous + 3);
    expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'forward-only');
});

test('legacy sequence initialization reserves numeric variants and prints beyond six digits without altering identifiers', function () {
    $fixture = $this->fixture;
    DB::statement('DROP SEQUENCE iomdms.stock_item_net_no_seq');
    DB::table('iomdms.stock_items')->insert([
        stockItemRow($fixture, 'net-0000999998'), stockItemRow($fixture, 'LEGACY-A17'), stockItemRow($fixture, 'NET-Other'),
    ]);
    $migration = require database_path('migrations/2026_12_06_000001_create_stock_item_net_no_sequence.php');
    $migration->up();
    expect(app(NetNumberGenerator::class)->issue(2))->toBe(['NET-999999', 'NET-1000000']);
    $migration->up();
    expect(app(NetNumberGenerator::class)->issue(1))->toBe(['NET-1000001']);
    expect(DB::table('iomdms.stock_items')->pluck('unique_net_no')->all())->toEqualCanonicalizing(['net-0000999998', 'LEGACY-A17', 'NET-Other']);
});

test('the migration rejects incompatible sequences, a sequence behind existing numbers and exhausted namespaces', function (string $scenario) {
    DB::statement('DROP SEQUENCE iomdms.stock_item_net_no_seq');
    if ($scenario === 'definition') {
        DB::statement('CREATE SEQUENCE iomdms.stock_item_net_no_seq AS BIGINT INCREMENT BY 2');
    }
    if ($scenario === 'behind') {
        DB::statement('CREATE SEQUENCE iomdms.stock_item_net_no_seq AS BIGINT');
        DB::table('iomdms.stock_items')->insert(stockItemRow($this->fixture, 'NET-000001'));
    }
    if ($scenario === 'exhausted') {
        DB::table('iomdms.stock_items')->insert(stockItemRow($this->fixture, 'NET-9223372036854775808'));
    }

    $migration = require database_path('migrations/2026_12_06_000001_create_stock_item_net_no_sequence.php');
    expect(fn () => $migration->up())->toThrow(RuntimeException::class, match ($scenario) {
        'definition' => 'incompatible definition', 'behind' => 'behind issued identifiers', default => 'no safe BIGINT',
    });
    if ($scenario === 'behind') {
        expect(DB::scalar('SELECT is_called FROM iomdms.stock_item_net_no_seq'))->toBeFalse();
    }
})->with(['definition', 'behind', 'exhausted']);

test('unavailable or exhausted numbering stops generation with no items', function (bool $exhausted) {
    DB::statement('DROP SEQUENCE iomdms.stock_item_net_no_seq');
    if ($exhausted) {
        DB::statement('CREATE SEQUENCE iomdms.stock_item_net_no_seq AS BIGINT MAXVALUE 2 START WITH 2');
    }

    expect(fn () => stockItemGenerate($this->fixture))->toThrow(RuntimeException::class, 'unavailable or exhausted');
    $this->assertDatabaseCount('iomdms.stock_items', 0);
})->with(['missing' => false, 'exhausted' => true]);

test('Supervisor item details have consistent counts, historical rates, pagination and return filters', function () {
    $fixture = $this->fixture;
    $stock = $fixture['stock'];
    $stock->update(['planned_quantity' => 30]);
    $fixture['net']->forceFill(['status' => NetTypeStatus::Discontinued])->save();
    $url = route('supervisor.weekly-stock.items', $stock);
    $this->actingAs($fixture['supervisor'])->get($url)->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('supervisor/weekly-stock/items')
            ->where('stock.worker_name', $fixture['worker']->name)->where('stock.zone_name', 'Item Fixture Zone')
            ->where('stock.status', 'planned')->where('remainingQuantity', 30)->where('items.total', 0)->has('breakdown', 0));

    foreach (range(1, 26) as $number) {
        DB::table('iomdms.stock_items')->insert(stockItemRow($fixture, 'TEST-'.str_pad((string) $number, 3, '0', STR_PAD_LEFT)));
    }
    $filters = ['outside_worker_id' => $fixture['worker']->user_id, 'week_start_date' => '2026-12-07'];
    $query = [...$filters, 'return_page' => 2, 'page' => 2];
    $this->get(route('supervisor.weekly-stock.items', ['stockId' => $stock->getKey(), ...$query]))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('items.total', 26)->where('remainingQuantity', 4)
            ->where('items.current_page', 2)->has('items.data', 1)->where('items.data.0.unique_net_no', 'TEST-026')
            ->where('items.data.0.applied_unit_price', '31.25')->where('items.data.0.type_name', $fixture['net']->type_name)
            ->where('items.data.0.status', 'planned')->where('items.data.0.progress_percent', 0)
            ->has('breakdown', 1)->where('breakdown.0.item_count', 26)
            ->where('backUrl', route('supervisor.weekly-stock.index', [...$filters, 'page' => 2])));
    foreach (['POST', 'PATCH', 'DELETE'] as $method) {
        $this->json($method, $url)->assertMethodNotAllowed();
    }
});

test('item detail denies guests, unverified users, wrong roles and missing profiles', function () {
    $url = route('supervisor.weekly-stock.items', $this->fixture['stock']);
    $this->get($url)->assertRedirect(route('login'));
    $this->actingAs($this->fixture['manager'])->get($url)->assertForbidden();
    $unverified = User::factory()->unverified()->create(['role' => UserRole::Supervisor]);
    $this->actingAs($unverified)->get($url)->assertRedirect(route('verification.notice'));
    $this->actingAs(User::factory()->create(['role' => UserRole::Supervisor]))->get($url)->assertForbidden();
});

test('item detail and generation fail closed for out-of-zone, missing or conflicting assignments', function () {
    $fixture = $this->fixture;
    $other = stockItemFixture();
    $url = route('supervisor.weekly-stock.items', $fixture['stock']);
    $this->actingAs($other['supervisor'])->get($url)->assertNotFound();
    expect(fn () => stockItemGenerate([...$fixture, 'supervisor' => $other['supervisor']]))->toThrow(HttpException::class);
    $this->actingAs($fixture['supervisor']);
    DB::table('iomdms.supervisor_zone_assignments')->where('assignment_id', $fixture['assignment'])->update(['status' => 'ended']);
    $this->get($url)->assertNotFound();
    DB::table('iomdms.supervisor_zone_assignments')->where('assignment_id', $fixture['assignment'])->update(['status' => 'active']);
    $conflict = [
        'manager_id' => $other['manager']->user_id, 'supervisor_id' => $other['supervisor']->user_id,
        'zone_id' => $fixture['zone'], 'effective_from' => '2026-11-30', 'status' => 'active',
    ];
    $id = DB::table('iomdms.supervisor_zone_assignments')->insertGetId($conflict, 'assignment_id');
    $this->get($url)->assertNotFound();
    expect(fn () => stockItemGenerate($fixture))->toThrow(HttpException::class);
    DB::table('iomdms.supervisor_zone_assignments')->where('assignment_id', $id)->update([
        'supervisor_id' => $fixture['supervisor']->user_id, 'zone_id' => $other['zone'],
    ]);
    $this->get($url)->assertNotFound();
    $this->assertDatabaseCount('iomdms.stock_items', 0);
});

function stockItemPgConnection(): Connection
{
    $config = DB::connection()->getConfig();
    $parameters = [
        'host' => $config['host'], 'port' => $config['port'], 'dbname' => 'iomdms_test',
        'user' => $config['username'], 'password' => $config['password'], 'sslmode' => $config['sslmode'], 'connect_timeout' => 5,
    ];
    $connectionString = collect($parameters)
        ->map(fn ($value, string $key) => $key."='".str_replace(['\\', "'"], ['\\\\', "\\'"], (string) $value)."'")
        ->implode(' ');
    $connection = @pg_connect($connectionString, PGSQL_CONNECT_FORCE_NEW);
    if (! $connection || pg_fetch_result(pg_query($connection, 'SELECT current_database()'), 0, 0) !== 'iomdms_test') {
        throw new RuntimeException('StockItem concurrency requires a verified iomdms_test connection.');
    }

    return $connection;
}

test('independent transactions issue globally distinct numbers without waiting for rollback or commit', function () {
    if (! extension_loaded('pgsql')) {
        $this->markTestSkipped('The native pgsql extension is required for independent PostgreSQL connections.');
    }
    $first = stockItemPgConnection();
    $second = stockItemPgConnection();
    $query = "SELECT nextval('iomdms.stock_item_net_no_seq')";

    try {
        pg_query($first, 'BEGIN');
        pg_query($second, 'BEGIN');
        pg_query($second, "SET LOCAL statement_timeout = '5s'");
        $issued = (int) pg_fetch_result(pg_query($first, $query), 0, 0);
        $concurrent = (int) pg_fetch_result(pg_query($second, $query), 0, 0);
        expect(pg_get_pid($first))->not->toBe(pg_get_pid($second))
            ->and($concurrent)->toBe($issued + 1);
        pg_query($first, 'ROLLBACK');
        expect((int) pg_fetch_result(pg_query($second, $query), 0, 0))->toBe($concurrent + 1);
    } finally {
        pg_close($first);
        pg_close($second);
    }
});

test('generation holds the parent and catalog locks while another PostgreSQL transaction waits', function (string $competingAction) {
    if (! extension_loaded('pgsql')) {
        $this->markTestSkipped('The native pgsql extension is required for asynchronous PostgreSQL queries.');
    }

    $default = DB::getDefaultConnection();
    $config = DB::connection()->getConfig();
    unset($config['name']);
    $writer = DB::connectUsing('stock_item_writer', $config);
    $contender = stockItemPgConnection();
    $fixture = null;
    $pending = false;

    try {
        expect($writer->scalar('SELECT current_database()'))->toBe('iomdms_test');
        DB::setDefaultConnection($writer->getName());
        $fixture = $writer->transaction(fn () => stockItemFixture());
        pg_query($contender, 'BEGIN');
        pg_query($contender, "SET LOCAL statement_timeout = '10s'");
        $stockId = $fixture['stock']->getKey();
        $netId = $fixture['net']->getKey();
        $query = match ($competingAction) {
            'price' => ['UPDATE iomdms.net_types SET unit_mfg_price = 99.95 WHERE net_type_id = $1', [$netId]],
            'deactivation' => ["UPDATE iomdms.net_types SET status = 'inactive' WHERE net_type_id = $1", [$netId]],
            default => ['SELECT stock_id FROM iomdms.stocks WHERE stock_id = $1 FOR UPDATE', [$stockId]],
        };

        stockItemGenerate($fixture, validation: function () use ($writer, $contender, $query, &$pending): void {
            $pending = pg_send_query_params($contender, $query[0], $query[1]);
            expect($pending)->toBeTrue();
            $deadline = microtime(true) + 5;
            do {
                $waiting = $writer->scalar('SELECT pg_backend_pid() = ANY(pg_blocking_pids(?::integer))', [pg_get_pid($contender)]);
                if (! $waiting) {
                    usleep(10000);
                }
            } while (! $waiting && microtime(true) < $deadline);
            expect($waiting)->toBeTrue();
        });

        expect(pg_get_result($contender))->toBeInstanceOf(Result::class)
            ->and(pg_get_result($contender))->toBeFalse();
        $pending = false;
        if (in_array($competingAction, ['price', 'deactivation'], true)) {
            pg_query($contender, 'COMMIT');
            $net = $fixture['net']->refresh();
            if ($competingAction === 'price') {
                expect($net->unit_mfg_price)->toBe('99.95');
            } else {
                expect($net->status)->toBe(NetTypeStatus::Inactive);
            }
            expect($fixture['stock']->items()->pluck('applied_unit_price')->all())->toBe(['120.50', '120.50', '120.50']);
        } else {
            $children = pg_query_params($contender, 'SELECT count(*) FROM iomdms.stock_items WHERE stock_id = $1', [$stockId]);
            expect(pg_fetch_result($children, 0, 0))->toBe('3');
            pg_query($contender, 'ROLLBACK');

            if ($competingAction === 'generation') {
                expect(fn () => stockItemGenerate($fixture))->toThrow(ValidationException::class, 'no existing items');
            } else {
                $this->actingAs($fixture['supervisor']);
                if ($competingAction === 'edit') {
                    $this->patchJson(route('supervisor.weekly-stock.update', $stockId), stockItemExpected($fixture['stock']))
                        ->assertUnprocessable()->assertJsonValidationErrors('batch');
                } else {
                    $this->postJson(route('supervisor.weekly-stock.cancel', $stockId))
                        ->assertUnprocessable()->assertJsonValidationErrors('batch');
                }
            }
        }
        expect($fixture['stock']->refresh()->status)->toBe(StockStatus::Planned)
            ->and($fixture['stock']->items()->count())->toBe(3);
    } finally {
        if ($pending) {
            while (pg_get_result($contender) !== false) {
                // Drain the result after the writer's transaction finishes or rolls back.
            }
        }
        pg_close($contender);
        DB::setDefaultConnection($default);
        try {
            if ($fixture !== null) {
                $writer->transaction(function () use ($writer, $fixture): void {
                    $writer->table('iomdms.stock_items')->where('stock_id', $fixture['stock']->getKey())->delete();
                    $writer->table('iomdms.stocks')->where('stock_id', $fixture['stock']->getKey())->delete();
                    $writer->table('iomdms.supervisor_zone_assignments')->where('assignment_id', $fixture['assignment'])->delete();
                    $writer->table('iomdms.net_types')->where('net_type_id', $fixture['net']->getKey())->delete();
                    $writer->table('iomdms.system_users')->whereIn('user_id', [
                        $fixture['worker']->user_id, $fixture['supervisor']->user_id, $fixture['manager']->user_id,
                    ])->delete();
                    $writer->table('iomdms.zones')->where('zone_id', $fixture['zone'])->delete();
                });
            }
        } finally {
            DB::purge($writer->getName());
        }
    }
})->with(['generation', 'edit', 'cancellation', 'price', 'deactivation']);
