<?php

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

require_once __DIR__.'/../../Support/StockItemFixtures.php';

function allocationParticipant(array $fixture, string $operation, bool $hold, string $estimate = '120.50'): array
{
    $input = new InputStream;
    $input->write(json_encode([
        'operation' => $operation, 'hold' => $hold, 'stock' => $fixture['stock']->getKey(),
        'expected' => stockItemExpected($fixture['stock']), 'net' => $fixture['net']->getKey(),
        'net_name' => $fixture['net']->type_name, 'supervisor' => $fixture['supervisor']->user_id,
        'manager' => $fixture['manager']->user_id,
        'estimate' => $estimate,
    ], JSON_THROW_ON_ERROR).PHP_EOL);
    if (! $hold) {
        $input->close();
    }
    $process = new Process([PHP_BINARY, base_path('tests/Support/StockAllocationParticipant.php')], base_path(), [
        'APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => 'iomdms_test', 'DB_URL' => '',
        'SESSION_DRIVER' => 'array', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync',
    ], $input, 45);
    $process->start();

    return [$process, $input];
}

function allocationParticipantOutput(Process $process, string $marker): string
{
    $deadline = microtime(true) + 15;
    do {
        if (preg_match('/^'.preg_quote($marker, '/').':([^\r\n]+)\r?$/m', $process->getOutput(), $match)) {
            return $match[1];
        }
        if (! $process->isRunning()) {
            break;
        }
        usleep(10000);
    } while (microtime(true) < $deadline);

    throw new RuntimeException("Allocation test process did not report $marker. Exit code: ".$process->getExitCode());
}

function allocationParticipantWaits(Connection $db, Process $contender, int $blockingPid): void
{
    $pid = (int) allocationParticipantOutput($contender, 'pid');
    expect($pid)->not->toBe($blockingPid);
    $deadline = microtime(true) + 10;
    do {
        if ($db->scalar('SELECT ?::integer = ANY(pg_blocking_pids(?::integer))', [$blockingPid, $pid])) {
            expect(true)->toBeTrue();

            return;
        }
        if (! $contender->isRunning()) {
            break;
        }
        usleep(10000);
    } while (microtime(true) < $deadline);

    throw new RuntimeException('PostgreSQL did not report the first transaction blocking the contender.');
}

function allocationConcurrencyConnection(): Connection
{
    $config = DB::connection()->getConfig();
    unset($config['name']);
    $db = DB::connectUsing('allocation_coordinator', $config);
    if (! app()->environment('testing') || $db->getDriverName() !== 'pgsql' ||
        $db->getDatabaseName() !== 'iomdms_test' || $db->scalar('SELECT current_database()') !== 'iomdms_test') {
        throw new RuntimeException('Allocation concurrency requires a verified iomdms_test connection.');
    }

    return $db;
}

function cleanAllocationConcurrencyFixtures(Connection $db, array $fixture): void
{
    $stock = $fixture['stock']->getKey();
    $worker = $fixture['worker']->user_id;
    $db->transaction(function () use ($db, $fixture, $stock, $worker): void {
        $db->table('iomdms.stock_items')->where('stock_id', $stock)->delete();
        $db->table('iomdms.stocks')->where('stock_id', $stock)->delete();
        $db->table('iomdms.availability_requests')->where('outside_worker_id', $worker)->delete();
        $db->table('iomdms.worker_qualifications')->where('outside_worker_id', $worker)->delete();
        $db->table('iomdms.supervisor_zone_assignments')->where('assignment_id', $fixture['assignment'])->delete();
        $db->table('iomdms.audit_logs')->where('entity_type', 'net_type')->where('entity_id', $fixture['net']->getKey())->delete();
        $db->table('iomdms.net_types')->where('net_type_id', $fixture['net']->getKey())->delete();
        $db->table('iomdms.system_users')->whereIn('user_id', [$worker, $fixture['supervisor']->user_id, $fixture['manager']->user_id])->delete();
        $db->table('iomdms.zones')->where('zone_id', $fixture['zone'])->delete();
    });
}

test('a second application or workforce participant sees the committed operation after a PostgreSQL lock wait', function (
    string $first, string $second, int $firstStatus, int $secondStatus, ?string $error, int $items, string $rate,
) {
    $default = DB::getDefaultConnection();
    $coordinator = allocationConcurrencyConnection();
    $fixture = $leader = $contender = null;
    try {
        DB::setDefaultConnection($coordinator->getName());
        $fixture = $coordinator->transaction(fn () => stockItemFixture());
        if (in_array('approve', [$first, $second], true)) {
            $coordinator->table('iomdms.availability_requests')->insert([
                'outside_worker_id' => $fixture['worker']->user_id, 'week_start_date' => '2026-12-07',
                'requested_capacity_percent' => 0, 'status' => 'pending',
            ]);
        }
        [$leader, $release] = allocationParticipant($fixture, $first, true);
        $leaderPid = (int) allocationParticipantOutput($leader, 'pid');
        $firstResult = json_decode(allocationParticipantOutput($leader, 'outcome'), true, flags: JSON_THROW_ON_ERROR);
        expect($firstResult['status'])->toBe($firstStatus);
        [$contender] = allocationParticipant($fixture, $second, false);
        allocationParticipantWaits($coordinator, $contender, $leaderPid);
        $release->write("commit\n");
        $release->close();
        expect($leader->wait())->toBe(0);

        $result = json_decode(allocationParticipantOutput($contender, 'outcome'), true, flags: JSON_THROW_ON_ERROR);
        $expectedError = $error === null ? [] : [str_replace('{net}', $fixture['net']->getKey(), $error)];
        expect($result)->toBe(['status' => $secondStatus, 'errors' => $expectedError])
            ->and($contender->wait())->toBe(0);
        $stored = $coordinator->table('iomdms.stock_items')->where('stock_id', $fixture['stock']->getKey())->get();
        expect($stored)->toHaveCount($items)
            ->and($stored->pluck('unique_net_no')->unique())->toHaveCount($items)
            ->and($stored->pluck('applied_unit_price')->all())->toBe(array_fill(0, $items, $rate));
        if (in_array('price', [$first, $second], true)) {
            $revision = $coordinator->table('iomdms.audit_logs')->where('action', 'piece_rate_revised')->where('entity_id', $fixture['net']->getKey())->sole();
            expect(json_decode($revision->old_values, true)['unit_mfg_price'])->toBe('120.50')
                ->and(json_decode($revision->new_values, true)['unit_mfg_price'])->toBe('99.95');
        }
        if ($first === 'price' && $second === 'allocate') {
            [$retry] = allocationParticipant($fixture, 'allocate', false, '99.95');
            expect(json_decode(allocationParticipantOutput($retry, 'outcome'), true)['status'])->toBe(201)
                ->and($retry->wait())->toBe(0)
                ->and($coordinator->table('iomdms.stock_items')->where('stock_id', $fixture['stock']->getKey())->pluck('applied_unit_price')->all())->toBe(['99.95', '99.95', '99.95']);
        }
    } finally {
        $contender?->stop(0);
        $leader?->stop(0);
        DB::setDefaultConnection($default);
        if ($fixture !== null) {
            cleanAllocationConcurrencyFixtures($coordinator, $fixture);
        }
        DB::purge($coordinator->getName());
    }
})->with([
    'same Stock' => ['allocate', 'allocate', 201, 422, 'already_allocated', 3, '120.50'],
    'Edit waits' => ['allocate', 'edit', 201, 422, 'batch', 3, '120.50'],
    'Cancel waits' => ['allocate', 'cancel', 201, 422, 'batch', 3, '120.50'],
    'Edit first' => ['edit', 'allocate', 302, 422, 'stale_stock', 0, ''],
    'Cancel first' => ['cancel', 'allocate', 302, 422, 'stock', 0, ''],
    'qualification removal waits' => ['allocate', 'remove', 201, 409, 'existing_commitments', 3, '120.50'],
    'capacity reduction waits' => ['allocate', 'reduce', 201, 409, 'existing_commitments', 3, '120.50'],
    'approval insertion waits' => ['allocate', 'unavailable', 201, 409, 'existing_commitments', 3, '120.50'],
    'pending approval waits' => ['allocate', 'approve', 201, 409, 'existing_commitments', 3, '120.50'],
    'qualification removal first' => ['remove', 'allocate', 200, 422, 'qualification.{net}', 0, ''],
    'capacity reduction first' => ['reduce', 'allocate', 200, 422, 'capacity.{net}', 0, ''],
    'approval inserted first' => ['unavailable', 'allocate', 200, 422, 'availability', 0, ''],
    'pending approval first' => ['approve', 'allocate', 200, 422, 'availability', 0, ''],
    'price update waits' => ['allocate', 'price', 201, 302, null, 3, '120.50'],
    'deactivation waits' => ['allocate', 'deactivation', 201, 302, null, 3, '120.50'],
    'price update first' => ['price', 'allocate', 302, 422, 'stale_rates', 0, ''],
    'competing Manager edit' => ['price', 'price_other', 302, 422, 'expected_unit_mfg_price', 0, ''],
    'deactivation first' => ['deactivation', 'allocate', 302, 422, 'lines', 0, ''],
]);

test('independent workers allocate while another worker transaction is open', function () {
    $default = DB::getDefaultConnection();
    $coordinator = allocationConcurrencyConnection();
    $fixtures = [];
    $leader = $other = null;
    try {
        DB::setDefaultConnection($coordinator->getName());
        $fixtures[] = $coordinator->transaction(fn () => stockItemFixture());
        $fixtures[] = $coordinator->transaction(fn () => stockItemFixture());
        [$leader, $release] = allocationParticipant($fixtures[0], 'allocate', true);
        expect(json_decode(allocationParticipantOutput($leader, 'outcome'), true)['status'])->toBe(201);
        [$other] = allocationParticipant($fixtures[1], 'allocate', false);
        expect(json_decode(allocationParticipantOutput($other, 'outcome'), true)['status'])->toBe(201)
            ->and($other->wait())->toBe(0);
        $release->write("commit\n");
        $release->close();
        expect($leader->wait())->toBe(0);
        $ids = array_map(fn ($fixture) => $fixture['stock']->getKey(), $fixtures);
        $items = $coordinator->table('iomdms.stock_items')->whereIn('stock_id', $ids)->get();
        expect($items->countBy('stock_id')->sortKeys()->values()->all())->toBe([3, 3])
            ->and($items->pluck('unique_net_no')->unique())->toHaveCount(6);
    } finally {
        $other?->stop(0);
        $leader?->stop(0);
        DB::setDefaultConnection($default);
        foreach ($fixtures as $fixture) {
            cleanAllocationConcurrencyFixtures($coordinator, $fixture);
        }
        DB::purge($coordinator->getName());
    }
});
