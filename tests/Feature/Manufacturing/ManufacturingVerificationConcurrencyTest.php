<?php

use App\Manufacturing\ManufacturingVerification;
use App\Models\Stock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

require_once __DIR__.'/../../Support/ManufacturingVerificationFixtures.php';

function verificationParticipantValue(Process $process, string $key): string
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

    throw new RuntimeException("Missing verification participant marker $key.");
}

test('independent verification operations observe committed evidence and current authority after contention', function (string $scenario) {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 12:00:00', Stock::BUSINESS_TIMEZONE));
    $default = DB::getDefaultConnection();
    $configuration = DB::connection()->getConfig();
    unset($configuration['name']);
    $db = DB::connectUsing('manufacturing_verification_coordinator', $configuration);
    if (! app()->environment('testing') || $db->getDriverName() !== 'pgsql' || $db->getDatabaseName() !== 'iomdms_test'
        || $db->scalar('SELECT current_database()') !== 'iomdms_test') {
        throw new RuntimeException('Verification concurrency requires a verified test database.');
    }

    $fixture = $transport = $process = null;
    $issue = verificationReportPayload();
    try {
        DB::setDefaultConnection($db->getName());
        [$fixture, $transport] = $db->transaction(function (): array {
            $fixture = verificationFixture();

            return [$fixture, verificationTransfer($fixture)];
        });
        $actor = $fixture['supervisor']->user_id;
        $item = $fixture['item'];
        $worker = $fixture['worker']->user_id;
        $stock = $fixture['stock']->getKey();
        $service = app(ManufacturingVerification::class);
        if (in_array($scenario, ['resolve then verify', 'conflicting resolutions'], true)) {
            expect($service->report($actor, $item, $issue['submission_id'], $issue['category'], $issue['description']))->toBeTrue();
        }

        $db->beginTransaction();
        switch ($scenario) {
            case 'same verification':
                expect($service->verify($actor, $item))->toBeTrue();
                break;
            case 'open issue first':
                expect($service->report($actor, $item, $issue['submission_id'], $issue['category'], $issue['description']))->toBeTrue();
                break;
            case 'resolve then verify':
            case 'conflicting resolutions':
                expect($service->resolve($actor, $item, $issue['submission_id'], 'Original evidence was reviewed.'))->toBeTrue();
                break;
            case 'custody moves first':
                // Test-only M05 writer using the shared header, worker and item locks.
                $db->table('iomdms.stocks')->where('stock_id', $stock)->lockForUpdate()->first();
                $db->table('iomdms.outside_workers')->where('user_id', $worker)->lock('FOR NO KEY UPDATE')->first();
                $db->table('iomdms.stock_items')->where('item_id', $item)->lockForUpdate()->first();
                workerManufacturingDelivery($fixture, [$item => 'transferred'], [
                    'type' => 'company_to_driver', 'route_stop_visit_id' => null,
                    'from_user_id' => $fixture['manager']->user_id, 'to_user_id' => $transport['driver'],
                ], $transport, '2026-12-07T08:25:00+05:30');
                break;
            case 'assignment changes first':
                $db->table('iomdms.supervisors')->where('user_id', $actor)->lockForUpdate()->first();
                $db->table('iomdms.zones')->where('zone_id', $fixture['zone'])->lockForUpdate()->first();
                $db->table('iomdms.supervisor_zone_assignments')->where('assignment_id', $fixture['assignment'])->update(assignmentTestCancellation());
                break;
        }
        $process = new Process([PHP_BINARY, base_path('tests/Support/ManufacturingVerificationParticipant.php')], base_path(), [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => 'iomdms_test', 'DB_URL' => '',
        ], json_encode([
            'supervisor' => $actor, 'item' => $item, 'issue' => $issue['submission_id'],
            'action' => $scenario === 'conflicting resolutions' ? 'resolve' : 'verify',
        ], JSON_THROW_ON_ERROR).PHP_EOL, 25);
        $process->start();
        $pid = (int) verificationParticipantValue($process, 'pid');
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

        $outcome = json_decode(verificationParticipantValue($process, 'result'), true, flags: JSON_THROW_ON_ERROR);
        expect($process->wait())->toBe(0);
        expect($outcome)->toBe(match ($scenario) {
            'same verification' => ['saved' => false],
            'resolve then verify' => ['saved' => true],
            'conflicting resolutions' => ['errors' => ['resolution_note']],
            'assignment changes first' => ['http' => 403],
            default => ['errors' => ['verification']],
        });
        $shouldVerify = in_array($scenario, ['same verification', 'resolve then verify'], true);
        $actual = $db->table('iomdms.stock_items')->where('item_id', $item)->firstOrFail();
        expect($actual->status)->toBe($shouldVerify ? 'verified' : 'completed');
        expect($db->table('iomdms.audit_logs')->where('entity_id', $item)->count())->toBe($shouldVerify ? 1 : 0);
        if ($scenario === 'conflicting resolutions') {
            expect($db->table('iomdms.stock_item_discrepancies')->where('discrepancy_id', $issue['submission_id'])->value('resolution_note'))
                ->toBe('Original evidence was reviewed.');
            expect($db->table('iomdms.audit_logs')->where('entity_id', $issue['submission_id'])->count())->toBe(2);
        }
    } finally {
        $process?->stop(0);
        while ($db->transactionLevel() > 0) {
            $db->rollBack();
        }
        DB::setDefaultConnection($default);
        if ($fixture !== null && $transport !== null) {
            $db->transaction(function () use ($db, $fixture, $transport, $issue): void {
                $stock = $fixture['stock']->getKey();
                $worker = $fixture['worker']->user_id;
                $db->table('iomdms.audit_logs')->whereIn('entity_id', [$fixture['item'], $issue['submission_id']])->delete();
                $db->table('iomdms.stock_item_discrepancies')->where('stock_item_id', $fixture['item'])->delete();
                $db->table('iomdms.stock_handover_items')->where('stock_item_id', $fixture['item'])->delete();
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
})->with(['same verification', 'open issue first', 'resolve then verify', 'conflicting resolutions', 'custody moves first', 'assignment changes first']);
