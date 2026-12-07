<?php

use App\Manufacturing\RecordWorkerProgress;
use App\Models\Stock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

require_once __DIR__.'/../../Support/WorkerManufacturingFixtures.php';

function workerConcurrentOutput(Process $process, string $key): string
{
    $deadline = microtime(true) + 10;
    do {
        if (preg_match('/^'.preg_quote($key, '/').':([^\r\n]+)\r?$/m', $process->getOutput(), $match)) {
            return $match[1];
        }
        if (! $process->isRunning()) {
            break;
        }
        usleep(10000);
    } while (microtime(true) < $deadline);

    throw new RuntimeException("Missing worker participant marker $key.");
}

test('an independent worker request waits and observes committed progress or custody', function (string $scenario) {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 12:00:00', Stock::BUSINESS_TIMEZONE));
    $default = DB::getDefaultConnection();
    $configuration = DB::connection()->getConfig();
    unset($configuration['name']);
    $db = DB::connectUsing('worker_progress_coordinator', $configuration);
    if (! app()->environment('testing') || $db->getDriverName() !== 'pgsql' || $db->getDatabaseName() !== 'iomdms_test'
        || $db->scalar('SELECT current_database()') !== 'iomdms_test') {
        throw new RuntimeException('Worker concurrency requires a verified test database.');
    }
    $fixture = $transport = $process = null;
    try {
        DB::setDefaultConnection($db->getName());
        [$fixture, $transport] = $db->transaction(function (): array {
            $f = workerManufacturingFixture();
            $transport = workerManufacturingDelivery($f, array_fill_keys($f['items'], 'transferred'));

            return [$f, $transport];
        });
        $worker = $fixture['worker']->user_id;
        $stock = $fixture['stock']->getKey();
        [$first, $second] = $fixture['items'];
        $db->beginTransaction();
        if ($scenario === 'collection commits first') {
            // Future M05 participant: header, worker, item, then an item-level custody event.
            $db->table('iomdms.stocks')->where('stock_id', $stock)->lockForUpdate()->first();
            $db->table('iomdms.outside_workers')->where('user_id', $worker)->lock('FOR NO KEY UPDATE')->first();
            $db->table('iomdms.stock_items')->where('item_id', $first)->lockForUpdate()->first();
            workerManufacturingDelivery($fixture, [$first => 'transferred'], [
                'type' => 'worker_to_driver', 'from_user_id' => $worker, 'to_user_id' => $transport['driver'],
            ], $transport, '2026-12-07T08:00:00+05:30');
        } else {
            expect(app(RecordWorkerProgress::class)->record($worker, $first, $scenario === 'stale lower' ? 3 : 5, 0))->toBeTrue();
        }
        $completedAt = $db->table('iomdms.stock_items')->where('item_id', $first)->value('completed_at');
        $process = new Process([PHP_BINARY, base_path('tests/Support/WorkerManufacturingParticipant.php')], base_path(), [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => 'iomdms_test', 'DB_URL' => '',
        ], json_encode([
            'worker' => $worker, 'item' => $scenario === 'different items' ? $second : $first,
            'sections' => $scenario === 'stale lower' ? 1 : 5, 'expected' => 0,
        ], JSON_THROW_ON_ERROR).PHP_EOL, 25);
        $process->start();
        $pid = (int) workerConcurrentOutput($process, 'pid');
        $leader = (int) $db->scalar('SELECT pg_backend_pid()');
        expect($pid)->not->toBe($leader);
        $deadline = microtime(true) + 8;
        do {
            $blocked = $db->scalar('SELECT ?::integer = ANY(pg_blocking_pids(?::integer))', [$leader, $pid]);
            if (! $blocked) {
                usleep(10000);
            }
        } while (! $blocked && $process->isRunning() && microtime(true) < $deadline);
        expect($blocked)->toBeTrue();
        $db->commit();
        $out = json_decode(workerConcurrentOutput($process, 'result'), true, flags: JSON_THROW_ON_ERROR);
        expect($process->wait())->toBe(0);
        expect($out)->toBe(match ($scenario) {
            'stale lower' => ['errors' => ['progress']],
            'same completion' => ['saved' => false],
            'different items' => ['saved' => true],
            'collection commits first' => ['errors' => ['delivery']],
        });
        expect($db->table('iomdms.stocks')->where('stock_id', $stock)->value('status'))->toBe(match ($scenario) {
            'different items' => 'completed', 'collection commits first' => 'planned', default => 'in_progress',
        });
        expect($db->table('iomdms.stock_items')->where('item_id', $first)->value('completed_at'))->toBe($completedAt);
        expect($db->table('iomdms.stock_items')->where('item_id', $first)->value('progress_percent'))->toBe(match ($scenario) {
            'stale lower' => 60, 'collection commits first' => 0, default => 100,
        });
        expect($db->table('iomdms.audit_logs')->whereIn('entity_id', $fixture['items'])->count())->toBe(match ($scenario) {
            'different items' => 2, 'collection commits first' => 0, default => 1,
        });
    } finally {
        $process?->stop(0);
        while ($db->transactionLevel() > 0) {
            $db->rollBack();
        }
        DB::setDefaultConnection($default);
        if ($fixture !== null && $transport !== null) {
            $stock = $fixture['stock']->getKey();
            $worker = $fixture['worker']->user_id;
            $db->transaction(function () use ($db, $fixture, $transport, $stock, $worker): void {
                $db->table('iomdms.audit_logs')->whereIn('entity_id', $fixture['items'])->delete();
                $db->table('iomdms.stock_handover_items')->whereIn('stock_item_id', $fixture['items'])->delete();
                $db->table('iomdms.stock_handovers')->where('stock_id', $stock)->delete();
                $db->table('iomdms.route_stop_visits')->where('visit_id', $transport['visit'])->delete();
                $db->table('iomdms.route_assignments')->where('assign_id', $transport['assignment'])->delete();
                $db->table('iomdms.routes')->where('route_id', $transport['route'])->delete();
                $db->table('iomdms.vehicles')->where('vehicle_id', $transport['vehicle'])->delete();
                $db->table('iomdms.stock_items')->where('stock_id', $stock)->delete();
                $db->table('iomdms.stocks')->where('stock_id', $stock)->delete();
                $db->table('iomdms.worker_qualifications')->where('outside_worker_id', $worker)->delete();
                $db->table('iomdms.supervisor_zone_assignments')->where('assignment_id', $fixture['assignment'])->delete();
                $db->table('iomdms.net_types')->where('net_type_id', $fixture['net']->getKey())->delete();
                $db->table('iomdms.system_users')->whereIn('user_id', [$worker, $fixture['supervisor']->user_id, $fixture['manager']->user_id, $transport['driver']])->delete();
                $db->table('iomdms.zones')->where('zone_id', $fixture['zone'])->delete();
            });
        }
        DB::purge($db->getName());
        CarbonImmutable::setTestNow();
    }
})->with(['stale lower', 'same completion', 'different items', 'collection commits first']);
