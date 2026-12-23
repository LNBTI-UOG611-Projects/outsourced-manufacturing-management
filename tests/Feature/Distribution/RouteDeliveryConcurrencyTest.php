<?php

use App\Distribution\ReceiverVerification;
use App\Distribution\RouteExecution;
use App\Distribution\StockHandover;
use App\Distribution\TransferOperation;
use App\Manufacturing\RecordWorkerProgress;
use App\Models\Stock;
use App\Models\User;
use App\UserRole;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;

require_once __DIR__.'/../../Support/RouteDeliveryFixtures.php';

function deliveryParticipantMarker(Process $process, string $key): string
{
    $limit = microtime(true) + 10;
    do {
        if (preg_match('/^'.preg_quote($key, '/').':([^\r\n]+)\r?$/m', $process->getOutput(), $result)) {
            return $result[1];
        }
        if (! $process->isRunning()) {
            break;
        }
        usleep(10000);
    } while (microtime(true) < $limit);
    throw new RuntimeException("Missing delivery participant marker $key.");
}

test('independent route operations serialize and recheck committed state', function (string $scenario) {
    $default = DB::getDefaultConnection();
    $config = DB::connection()->getConfig();
    unset($config['name']);
    $db = DB::connectUsing('route_delivery_coordinator', $config);
    if (! app()->environment('testing') || $db->getDriverName() !== 'pgsql'
        || $db->getDatabaseName() !== 'iomdms_test' || $db->scalar('SELECT current_database()') !== 'iomdms_test') {
        throw new RuntimeException('Route delivery contention requires verified iomdms_test.');
    }
    $f = $second = $alternate = $process = $laterJourney = null;
    try {
        DB::setDefaultConnection($db->getName());
        $f = $db->transaction(fn () => routeDeliveryFixture(1));
        $service = app(StockHandover::class);
        $driver = $f['driver']->user_id;
        $supervisor = $f['supervisor']->user_id;
        $worker = $f['worker']->user_id;
        $item = $f['items'][0];
        $stock = $f['stock']->getKey();
        $journey = $f['journey'];
        $dispatchArgs = [$supervisor, $journey, null, $stock, (string) Str::uuid(), [$item => 'transferred'], null, TransferOperation::Dispatch];
        $arrival = [$driver, $journey, $f['stop'], 'arrive', null];
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 12:01:00', Stock::BUSINESS_TIMEZONE));
        if (in_array($scenario, ['different stops'], true)) {
            $second = User::factory()->create(['role' => UserRole::Worker]);
            $db->table('iomdms.company_staff')->insert(['user_id' => $second->user_id, 'employee_code' => 'D-'.Str::uuid(), 'onboarding_status' => 'completed', 'onboarding_completed_at' => now()]);
            $db->table('iomdms.outside_workers')->insert(['user_id' => $second->user_id, 'zone_id' => $f['zone'], 'address' => 'Workshop']);
            $next = $db->table('iomdms.route_stops')->insertGetId(['route_id' => $f['route'], 'outside_worker_id' => $second->user_id, 'stop_sequence' => 2], 'stop_id');
        }
        if ($scenario === 'different drivers') {
            $alternate = $db->transaction(fn () => routeDeliveryFixture(1));
            $db->table('iomdms.route_assignments')->where('assign_id', $alternate['journey'])->update(['route_id' => $f['route']]);
        }
        $visit = null;
        $receiverRace = in_array($scenario, ['duplicate receiver confirmation', 'competing receiver confirmation'], true);
        if ($receiverRace) {
            $service->transfer(...[...$dispatchArgs, custodySessionRequest($supervisor)]);
        }
        $collectionScenarios = ['duplicate collection', 'competing collection', 'collection before progress', 'completion before collection', 'collection before departure',
            'departure before collection', 'receipt before verification', 'duplicate receipt', 'revocation before receipt', 'collection before receipt',
            'redelivery before progress', 'progress before redelivery', 'receipt during stock history'];
        $collecting = in_array($scenario, $collectionScenarios, true);
        $continuing = in_array($scenario, ['redelivery before progress', 'progress before redelivery'], true);
        $unused = in_array($scenario, ['unused receipt before delivery', 'unused redispatch before repeated receipt'], true);
        if ($collecting || in_array($scenario, ['same delivery', 'delivery before departure', 'departure before delivery', 'delivery before progress', 'progress before delivery', 'assignment before delivery'], true)) {
            receiverVerifiedTransfer(...$dispatchArgs);
            $visit = $service->visit(...$arrival)['id'];
        }
        $delivery = [$driver, $journey, $visit, $stock, (string) Str::uuid(), [$item => 'transferred'], null, TransferOperation::Deliver];
        $collection = [$driver, $journey, $visit, $stock, (string) Str::uuid(), [$item => 'transferred'], null, TransferOperation::Collect];
        $receipt = [$supervisor, $journey, null, $stock, (string) Str::uuid(), [$item => 'transferred'], null, TransferOperation::Receive];
        $depart = [$driver, $journey, $f['stop'], 'depart', null];
        if ($unused) {
            receiverVerifiedTransfer(...$dispatchArgs);
            $delivery[2] = $service->visit(...$arrival)['id'];
            $receipt[6] = 'The delivery was cancelled at the stop.';
            $service->visit($driver, $journey, $f['stop'], 'depart', $receipt[6]);
        }
        if ($collecting) {
            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 12:02:00', Stock::BUSINESS_TIMEZONE));
            expect(receiverVerifiedTransfer(...$delivery)['saved'])->toBeTrue();
            $db->table('iomdms.stocks')->where('stock_id', $stock)->update(['week_start_date' => '2026-11-30']);
        }
        $terminal = in_array($scenario, ['receipt before verification', 'duplicate receipt', 'revocation before receipt', 'receipt during stock history'], true);
        if ($terminal) {
            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 12:02:30', Stock::BUSINESS_TIMEZONE));
            app(RecordWorkerProgress::class)->record($worker, $item, 5, 0);
            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 12:03:00', Stock::BUSINESS_TIMEZONE));
            expect(receiverVerifiedTransfer(...$collection)['saved'])->toBeTrue();
            expect($service->visit(...$depart)['saved'])->toBeTrue();
        }
        if ($continuing || $scenario === 'unused redispatch before repeated receipt') {
            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 12:02:30', Stock::BUSINESS_TIMEZONE));
            if ($continuing) {
                app(RecordWorkerProgress::class)->record($worker, $item, 1, 0);
                CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 12:03:00', Stock::BUSINESS_TIMEZONE));
                receiverVerifiedTransfer(...$collection);
                $service->visit(...$depart);
            }
            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 12:03:10', Stock::BUSINESS_TIMEZONE));
            receiverVerifiedTransfer(...$receipt);
            $db->table('iomdms.route_assignments')->where('assign_id', $journey)->update(['status' => 'completed', 'finished_at' => '2026-12-07T12:03:20+05:30']);
            $laterJourney = $db->table('iomdms.route_assignments')->insertGetId([
                'route_id' => $f['route'], 'delivery_staff_id' => $driver, 'vehicle_id' => $f['vehicle'], 'schedule_date' => '2026-12-07',
                'status' => 'in_progress', 'started_at' => '2026-12-07T12:03:25+05:30',
            ], 'assign_id');
            $redispatch = array_replace($dispatchArgs, [1 => $laterJourney, 4 => (string) Str::uuid()]);
            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 12:03:30', Stock::BUSINESS_TIMEZONE));
            if ($continuing) {
                receiverVerifiedTransfer(...array_replace($redispatch, [6 => 'Continue weaving with the assigned Worker.', 7 => TransferOperation::Continue]));
                $laterVisit = $service->visit(...array_replace($arrival, [1 => $laterJourney]))['id'];
                $redelivery = array_replace($delivery, [1 => $laterJourney, 2 => $laterVisit, 4 => (string) Str::uuid()]);
            }
        }
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 12:04:00', Stock::BUSINESS_TIMEZONE));
        $db->beginTransaction();
        $readBarrier = (int) $db->scalar('SELECT pg_backend_pid()');
        [$operation, $args, $expected] = match ($scenario) {
            'duplicate receiver confirmation' => ['confirm', [$driver, $dispatchArgs[4], [$item]], ['saved' => false]],
            'competing receiver confirmation' => ['confirm', [$driver, $dispatchArgs[4], []], ['http' => 409]],
            'same arrival' => ['visit', $arrival, ['saved' => false]],
            'different stops' => ['visit', [$driver, $journey, $next, 'arrive', null], ['errors' => ['operation']]],
            'same dispatch' => ['transfer', $dispatchArgs, ['saved' => false]],
            'different drivers' => ['transfer', array_replace($dispatchArgs, [1 => $alternate['journey'], 4 => (string) Str::uuid()]), ['errors' => ['operation']]],
            'same delivery' => ['transfer', $delivery, ['saved' => false]],
            'delivery before departure' => ['visit', $depart, ['saved' => true]],
            'departure before delivery', 'assignment before delivery' => ['transfer', $delivery, ['errors' => ['operation']]],
            'delivery before progress' => ['progress', [$worker, $item, 1, 0], ['saved' => true]],
            'progress before delivery' => ['progress', [$worker, $item, 1, 0], ['errors' => ['delivery']]],
            'zone change before dispatch' => ['transfer', $dispatchArgs, ['http' => 403]],
            'dispatch before zone change' => ['change_zone', [$supervisor, $f['zone'], $f['assignment']], ['saved' => true]],
            'duplicate collection' => ['transfer', $collection, ['saved' => false]],
            'competing collection' => ['transfer', array_replace($collection, [4 => (string) Str::uuid()]), ['errors' => ['operation']]],
            'collection before progress' => ['progress', [$worker, $item, 5, 0], ['errors' => ['delivery']]],
            'completion before collection' => ['transfer', $collection, ['saved' => true]],
            'collection before departure' => ['visit', $depart, ['saved' => true]],
            'departure before collection' => ['transfer', $collection, ['errors' => ['operation']]],
            'receipt before verification' => ['verify', [$supervisor, $item], ['saved' => true]],
            'duplicate receipt' => ['transfer', $receipt, ['saved' => false]],
            'revocation before receipt' => ['transfer', $receipt, ['http' => 403]],
            'collection before receipt' => ['transfer', $receipt, ['errors' => ['operation']]],
            'unused receipt before delivery' => ['transfer', $delivery, ['errors' => ['operation']]],
            'unused redispatch before repeated receipt' => ['transfer', $receipt, ['saved' => false]],
            'redelivery before progress' => ['progress', [$worker, $item, 2, 20], ['saved' => true]],
            'progress before redelivery' => ['transfer', $redelivery, ['saved' => true]],
            'receipt during stock history' => ['read_history', [$item, $readBarrier], [
                'before' => 'driver', 'same_snapshot' => true, 'after' => 'company', 'new_line' => true,
            ]],
        };
        switch ($scenario) {
            case 'duplicate receiver confirmation':
            case 'competing receiver confirmation':
                $request = custodySessionRequest($driver);
                $request->merge(['confirmed' => true, 'received_ids' => [$item]]);
                expect(app(ReceiverVerification::class)->confirm($request, $dispatchArgs[4])['saved'])->toBeTrue();
                break;
            case 'same arrival':
            case 'different stops':
                expect($service->visit(...$arrival)['saved'])->toBeTrue();
                break;
            case 'same dispatch':
            case 'different drivers':
            case 'dispatch before zone change':
                expect(receiverVerifiedTransfer(...$dispatchArgs)['saved'])->toBeTrue();
                break;
            case 'departure before delivery':
                expect($service->visit($driver, $journey, $f['stop'], 'depart', 'The Worker was unavailable.')['saved'])->toBeTrue();
                break;
            case 'assignment before delivery':
                app(RouteExecution::class)->lockDriver($driver);
                $db->table('iomdms.route_assignments')->where('assign_id', $journey)->update(['status' => 'cancelled']);
                break;
            case 'zone change before dispatch':
            case 'revocation before receipt':
                // Test-only M02 writer takes the same endpoint locks before changing an assignment.
                $db->table('iomdms.supervisors')->where('user_id', $supervisor)->lockForUpdate()->firstOrFail();
                $db->table('iomdms.zones')->where('zone_id', $f['zone'])->lockForUpdate()->firstOrFail();
                $db->table('iomdms.supervisor_zone_assignments')->where('assignment_id', $f['assignment'])->update(assignmentTestCancellation());
                break;
            case 'duplicate collection':
            case 'competing collection':
            case 'collection before progress':
            case 'collection before departure':
            case 'collection before receipt':
                expect(receiverVerifiedTransfer(...$collection)['saved'])->toBeTrue();
                break;
            case 'completion before collection':
                expect(app(RecordWorkerProgress::class)->record($worker, $item, 5, 0))->toBeTrue();
                break;
            case 'departure before collection':
                expect($service->visit(...$depart)['saved'])->toBeTrue();
                break;
            case 'receipt before verification':
            case 'duplicate receipt':
            case 'unused receipt before delivery':
                expect(receiverVerifiedTransfer(...$receipt)['saved'])->toBeTrue();
                break;
            case 'receipt during stock history':
                $db->select('SELECT pg_advisory_xact_lock(?::bigint)', [$readBarrier]);
                expect(receiverVerifiedTransfer(...$receipt)['saved'])->toBeTrue();
                break;
            case 'unused redispatch before repeated receipt':
                expect(receiverVerifiedTransfer(...$redispatch)['saved'])->toBeTrue();
                break;
            case 'redelivery before progress':
                expect(receiverVerifiedTransfer(...$redelivery)['saved'])->toBeTrue();
                break;
            case 'progress before redelivery':
                $db->table('iomdms.stocks')->where('stock_id', $stock)->lockForUpdate()->firstOrFail();
                expect(fn () => app(RecordWorkerProgress::class)->record($worker, $item, 2, 20))->toThrow(ValidationException::class);
                break;
            case 'progress before delivery':
                $db->table('iomdms.stocks')->where('stock_id', $stock)->lockForUpdate()->first();
                break;
            default:
                expect(receiverVerifiedTransfer(...$delivery)['saved'])->toBeTrue();
        }

        $process = new Process([PHP_BINARY, base_path('tests/Support/RouteDeliveryParticipant.php')], base_path(), [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => 'iomdms_test', 'DB_URL' => '', 'DATABASE_URL' => '',
        ], json_encode(compact('operation', 'args'), JSON_THROW_ON_ERROR).PHP_EOL, 25);
        $process->start();
        $pid = (int) deliveryParticipantMarker($process, 'pid');
        $leader = (int) $db->scalar('SELECT pg_backend_pid()');
        expect($pid)->not->toBe($leader);
        if ($operation === 'read_history') {
            expect(deliveryParticipantMarker($process, 'snapshot'))->toBe('driver');
        }
        $limit = microtime(true) + 8;
        do {
            $blocked = $db->scalar('SELECT ?::integer = ANY(pg_blocking_pids(?::integer))', [$leader, $pid]);
            if (! $blocked) {
                usleep(10000);
            }
        } while (! $blocked && $process->isRunning() && microtime(true) < $limit);
        expect($blocked)->toBeTrue();
        $db->commit();
        expect(json_decode(deliveryParticipantMarker($process, 'result'), true, flags: JSON_THROW_ON_ERROR))->toBe($expected);
        expect($process->wait())->toBe(0);
        $handoverCount = match ($scenario) {
            'same arrival', 'different stops', 'zone change before dispatch' => 0,
            'same delivery', 'delivery before departure', 'delivery before progress' => 2,
            'departure before collection' => 2,
            'unused receipt before delivery' => 2,
            'duplicate collection', 'competing collection', 'collection before progress', 'completion before collection', 'collection before departure',
            'collection before receipt', 'revocation before receipt', 'unused redispatch before repeated receipt' => 3,
            'receipt before verification', 'duplicate receipt', 'receipt during stock history' => 4,
            'redelivery before progress', 'progress before redelivery' => 6,
            default => 1,
        };
        expect($db->table('iomdms.stock_handovers')->where('stock_id', $stock)->count())->toBe($handoverCount);
        expect($db->table('iomdms.stock_items')->where('item_id', $item)->value('progress_percent'))->toBe(match (true) {
            $scenario === 'redelivery before progress' => 40,
            $scenario === 'delivery before progress' || $scenario === 'progress before redelivery' => 20,
            $terminal || $scenario === 'completion before collection' => 100,
            default => 0,
        });
        if ($scenario === 'completion before collection' || $scenario === 'collection before progress') {
            $snapshot = json_decode($db->table('iomdms.audit_logs')->where('entity_id', $collection[4])->value('new_values'), true, flags: JSON_THROW_ON_ERROR);
            expect($snapshot['snapshots'][$item]['classification'])->toBe($scenario === 'completion before collection' ? 'completed_manufacturing' : 'incomplete_manufacturing');
        }
        if ($receiverRace) {
            expect($db->table('iomdms.stock_handover_items')->where('handover_id', $dispatchArgs[4])->where('outcome', 'transferred')->count())->toBe(1);
            expect($db->table('iomdms.audit_logs')->where('entity_id', $dispatchArgs[4])->count())->toBe(2);
            expect($db->table('iomdms.stock_handovers')->where('handover_id', $dispatchArgs[4])->value('status'))->toBe('completed');
        }
        if (str_contains($scenario, 'zone change')) {
            expect($db->table('iomdms.supervisor_zone_assignments')->where('assignment_id', $f['assignment'])->value('status'))->toBe('cancelled');
            expect($db->table('iomdms.audit_logs')->where('entity_id', $dispatchArgs[4])->count())->toBe($handoverCount * 2);
        }
        if ($scenario === 'progress before delivery') {
            expect(receiverVerifiedTransfer(...$delivery)['saved'])->toBeTrue();
        }
    } finally {
        $process?->stop(0);
        while ($db->transactionLevel() > 0) {
            $db->rollBack();
        }
        DB::setDefaultConnection($default);
        if ($f !== null) {
            cleanupReceiverCustodyFixtures($db, function () use ($db, $f, $second, $alternate, $laterJourney): void {
                foreach (array_filter([$alternate, $f]) as $case) {
                    $stock = $case['stock']->getKey();
                    $worker = $case['worker']->user_id;
                    $journeyIds = $case === $f && $laterJourney !== null ? [$case['journey'], $laterJourney] : [$case['journey']];
                    $visits = $db->table('iomdms.route_stop_visits')->whereIn('route_assignment_id', $journeyIds)->pluck('visit_id');
                    $headers = $db->table('iomdms.stock_handovers')->where('stock_id', $stock)->pluck('handover_id');
                    $db->table('iomdms.audit_logs')->whereIn('entity_id', $visits->concat($headers)->concat($case['items']))->delete();
                    $db->table('iomdms.stock_handover_items')->whereIn('handover_id', $headers)->delete();
                    $db->table('iomdms.stock_handovers')->whereIn('handover_id', $headers)->delete();
                    $db->table('iomdms.route_stop_visits')->whereIn('visit_id', $visits)->delete();
                    $db->table('iomdms.route_assignments')->whereIn('assign_id', $journeyIds)->delete();
                    $db->table('iomdms.routes')->where('route_id', $case['route'])->delete();
                    $db->table('iomdms.vehicles')->where('vehicle_id', $case['vehicle'])->delete();
                    $db->table('iomdms.stock_items')->where('stock_id', $stock)->delete();
                    $db->table('iomdms.stocks')->where('stock_id', $stock)->delete();
                    $db->table('iomdms.worker_qualifications')->where('outside_worker_id', $worker)->delete();
                    $db->table('iomdms.supervisor_zone_assignments')->where('assignment_id', $case['assignment'])->delete();
                    $db->table('iomdms.net_types')->where('net_type_id', $case['net']->getKey())->delete();
                    if ($case === $f && $second !== null) {
                        $db->table('iomdms.system_users')->where('user_id', $second->user_id)->delete();
                    }
                    $db->table('iomdms.system_users')->whereIn('user_id', [$worker, $case['supervisor']->user_id, $case['manager']->user_id, $case['driver']->user_id])->delete();
                    $db->table('iomdms.zones')->where('zone_id', $case['zone'])->delete();
                }
            });
        }
        DB::purge($db->getName());
        CarbonImmutable::setTestNow();
    }
})->with(['duplicate receiver confirmation', 'competing receiver confirmation', 'same arrival', 'different stops', 'same dispatch', 'different drivers', 'same delivery', 'delivery before departure', 'departure before delivery', 'delivery before progress', 'progress before delivery', 'assignment before delivery', 'zone change before dispatch', 'dispatch before zone change',
    'duplicate collection', 'competing collection', 'collection before progress', 'completion before collection', 'collection before departure', 'departure before collection',
    'receipt before verification', 'duplicate receipt', 'revocation before receipt', 'collection before receipt',
    'unused receipt before delivery', 'unused redispatch before repeated receipt', 'redelivery before progress', 'progress before redelivery', 'receipt during stock history']);
