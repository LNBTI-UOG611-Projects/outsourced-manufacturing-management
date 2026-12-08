<?php

use App\Distribution\RouteExecution;
use App\Distribution\StockHandover;
use App\Models\Stock;
use App\Models\User;
use App\UserRole;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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
    $f = $second = $alternate = $process = null;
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
        $dispatchArgs = [$supervisor, $journey, null, $stock, (string) Str::uuid(), [$item => 'transferred'], null];
        $arrival = [$driver, $journey, $f['stop'], 'arrive', null];
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 12:01:00', Stock::BUSINESS_TIMEZONE));
        if (in_array($scenario, ['different stops'], true)) {
            $second = User::factory()->create(['role' => UserRole::Worker]);
            $db->table('iomdms.company_staff')->insert(['user_id' => $second->user_id, 'employee_code' => 'D-'.Str::uuid(), 'status' => 'active']);
            $db->table('iomdms.outside_workers')->insert(['user_id' => $second->user_id, 'zone_id' => $f['zone'], 'address' => 'Workshop']);
            $next = $db->table('iomdms.route_stops')->insertGetId(['route_id' => $f['route'], 'outside_worker_id' => $second->user_id, 'stop_sequence' => 2], 'stop_id');
        }
        if ($scenario === 'different drivers') {
            $alternate = $db->transaction(fn () => routeDeliveryFixture(1));
            $db->table('iomdms.route_assignments')->where('assign_id', $alternate['journey'])->update(['route_id' => $f['route']]);
        }
        $visit = null;
        if (in_array($scenario, ['same delivery', 'delivery before departure', 'departure before delivery', 'delivery before progress', 'progress before delivery', 'assignment before delivery'], true)) {
            $service->transfer(...$dispatchArgs);
            $visit = $service->visit(...$arrival)['id'];
        }
        $delivery = [$driver, $journey, $visit, $stock, (string) Str::uuid(), [$item => 'transferred'], null];
        $depart = [$driver, $journey, $f['stop'], 'depart', null];
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 12:04:00', Stock::BUSINESS_TIMEZONE));
        $db->beginTransaction();
        [$operation, $args, $expected] = match ($scenario) {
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
        };
        switch ($scenario) {
            case 'same arrival':
            case 'different stops':
                expect($service->visit(...$arrival)['saved'])->toBeTrue();
                break;
            case 'same dispatch':
            case 'different drivers':
            case 'dispatch before zone change':
                expect($service->transfer(...$dispatchArgs)['saved'])->toBeTrue();
                break;
            case 'departure before delivery':
                expect($service->visit($driver, $journey, $f['stop'], 'depart', 'The Worker was unavailable.')['saved'])->toBeTrue();
                break;
            case 'assignment before delivery':
                app(RouteExecution::class)->lockDriver($driver);
                $db->table('iomdms.route_assignments')->where('assign_id', $journey)->update(['status' => 'cancelled']);
                break;
            case 'zone change before dispatch':
                // Test-only M02 writer takes the same endpoint locks before changing an assignment.
                $db->table('iomdms.supervisors')->where('user_id', $supervisor)->lockForUpdate()->firstOrFail();
                $db->table('iomdms.zones')->where('zone_id', $f['zone'])->lockForUpdate()->firstOrFail();
                $db->table('iomdms.supervisor_zone_assignments')->where('assignment_id', $f['assignment'])->update(['status' => 'cancelled']);
                break;
            case 'progress before delivery':
                $db->table('iomdms.stocks')->where('stock_id', $stock)->lockForUpdate()->first();
                break;
            default:
                expect($service->transfer(...$delivery)['saved'])->toBeTrue();
        }

        $process = new Process([PHP_BINARY, base_path('tests/Support/RouteDeliveryParticipant.php')], base_path(), [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => 'iomdms_test', 'DB_URL' => '',
        ], json_encode(compact('operation', 'args'), JSON_THROW_ON_ERROR).PHP_EOL, 25);
        $process->start();
        $pid = (int) deliveryParticipantMarker($process, 'pid');
        $leader = (int) $db->scalar('SELECT pg_backend_pid()');
        expect($pid)->not->toBe($leader);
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
            default => 1,
        };
        expect($db->table('iomdms.stock_handovers')->where('stock_id', $stock)->count())->toBe($handoverCount);
        expect($db->table('iomdms.stock_items')->where('item_id', $item)->value('progress_percent'))->toBe($scenario === 'delivery before progress' ? 20 : 0);
        if (str_contains($scenario, 'zone change')) {
            expect($db->table('iomdms.supervisor_zone_assignments')->where('assignment_id', $f['assignment'])->value('status'))->toBe('cancelled');
            expect($db->table('iomdms.audit_logs')->where('entity_id', $dispatchArgs[4])->count())->toBe($handoverCount);
        }
        if ($scenario === 'progress before delivery') {
            expect($service->transfer(...$delivery)['saved'])->toBeTrue();
        }
    } finally {
        $process?->stop(0);
        while ($db->transactionLevel() > 0) {
            $db->rollBack();
        }
        DB::setDefaultConnection($default);
        if ($f !== null) {
            $db->transaction(function () use ($db, $f, $second, $alternate): void {
                foreach (array_filter([$alternate, $f]) as $case) {
                    $stock = $case['stock']->getKey();
                    $worker = $case['worker']->user_id;
                    $visits = $db->table('iomdms.route_stop_visits')->where('route_assignment_id', $case['journey'])->pluck('visit_id');
                    $headers = $db->table('iomdms.stock_handovers')->where('stock_id', $stock)->pluck('handover_id');
                    $db->table('iomdms.audit_logs')->whereIn('entity_id', $visits->concat($headers)->concat($case['items']))->delete();
                    $db->table('iomdms.stock_handover_items')->whereIn('handover_id', $headers)->delete();
                    $db->table('iomdms.stock_handovers')->whereIn('handover_id', $headers)->delete();
                    $db->table('iomdms.route_stop_visits')->whereIn('visit_id', $visits)->delete();
                    $db->table('iomdms.route_assignments')->where('assign_id', $case['journey'])->delete();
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
})->with(['same arrival', 'different stops', 'same dispatch', 'different drivers', 'same delivery', 'delivery before departure', 'departure before delivery', 'delivery before progress', 'progress before delivery', 'assignment before delivery', 'zone change before dispatch', 'dispatch before zone change']);
