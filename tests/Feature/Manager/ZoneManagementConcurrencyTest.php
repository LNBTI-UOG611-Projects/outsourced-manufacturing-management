<?php

use App\Zones\AssignmentPeriod;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

function zoneParticipantMarker(Process $process, string $marker): string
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
    throw new RuntimeException('Zone participant did not report '.$marker.': '.$process->getErrorOutput());
}

test('simultaneous assignment operations serialize and reject zone or Supervisor conflicts', function (string $conflict) {
    $default = DB::getDefaultConnection();
    $config = DB::connection()->getConfig();
    unset($config['name']);
    $db = DB::connectUsing('zone_assignment_coordinator', $config);
    if (! app()->environment('testing') || $db->getDriverName() !== 'pgsql' || $db->scalar('SELECT current_database()') !== 'iomdms_test') {
        throw new RuntimeException('Unsafe zone concurrency connection.');
    }
    $fixture = null;
    $leader = $contender = null;
    try {
        DB::setDefaultConnection($db->getName());
        $fixture = $db->transaction(function () use ($db): array {
            return ['actors' => [completedStaffTestUser('manager'), completedStaffTestUser('manager')],
                'supervisors' => [completedStaffTestUser('supervisor'), completedStaffTestUser('supervisor')],
                'zones' => [$db->table('iomdms.zones')->insertGetId(['zone_name' => 'Concurrency zone A', 'delivery_day' => 1], 'zone_id'), $db->table('iomdms.zones')->insertGetId(['zone_name' => 'Concurrency zone B', 'delivery_day' => 2], 'zone_id')]];
        });
        $mode = str_starts_with($conflict, 'raw ') ? 'raw' : ($conflict === 'renewal' ? 'renew' : 'assign');
        $parent = $mode === 'renew' ? $db->table('iomdms.supervisor_zone_assignments')->insertGetId(['manager_id' => $fixture['actors'][0]->getKey(), 'supervisor_id' => $fixture['supervisors'][0]->getKey(), 'zone_id' => $fixture['zones'][0], 'effective_from' => AssignmentPeriod::today(), 'effective_to' => AssignmentPeriod::today(), 'status' => 'active'], 'assignment_id') : null;
        $start = function (int $actor, int $zone, int $supervisor, bool $hold) use ($fixture, $mode, $parent): array {
            $input = new InputStream;
            $input->write(json_encode(['actor' => $fixture['actors'][$actor]->getKey(), 'zone' => $fixture['zones'][$zone], 'supervisor' => $fixture['supervisors'][$supervisor]->getKey(), 'hold' => $hold, 'mode' => $mode, 'parent' => $parent, 'photo_root' => Storage::disk('local')->path('')], JSON_THROW_ON_ERROR).PHP_EOL);
            if (! $hold) {
                $input->close();
            }
            $process = new Process([PHP_BINARY, base_path('tests/Support/ZoneAssignmentParticipant.php')], base_path(), ['APP_ENV' => 'testing', 'DB_DATABASE' => 'iomdms_test', 'DB_CONNECTION' => 'pgsql', 'DB_URL' => '', 'SESSION_DRIVER' => 'array', 'CACHE_STORE' => 'array'], $input, 40);
            $process->start();

            return [$process, $input];
        };
        [$leader, $release] = $start(0, 0, 0, true);
        $leaderPid = (int) zoneParticipantMarker($leader, 'pid');
        expect(json_decode(zoneParticipantMarker($leader, 'outcome'), true)['status'])->toBe(201);
        [$contender] = $start(1, in_array($conflict, ['Supervisor', 'raw Supervisor'], true) ? 1 : 0, in_array($conflict, ['zone', 'raw zone'], true) ? 1 : 0, false);
        $contenderPid = (int) zoneParticipantMarker($contender, 'pid');
        $deadline = microtime(true) + 10;
        $blocked = false;
        do {
            $blocked = $db->scalar('SELECT ?::integer = ANY(pg_blocking_pids(?::integer))', [$leaderPid, $contenderPid]);
            if (! $blocked) {
                usleep(10000);
            }
        } while (! $blocked && $contender->isRunning() && microtime(true) < $deadline);
        expect($blocked)->toBeTrue();
        $release->write("commit\n");
        $release->close();
        expect($leader->wait())->toBe(0);
        expect(json_decode(zoneParticipantMarker($contender, 'outcome'), true))->toBe(['status' => 422, 'errors' => [$mode === 'raw' ? 'database_overlap' : ($mode === 'renew' ? 'assignment' : 'effective_from')]]);
        expect($contender->wait())->toBe(0)->and($db->table('iomdms.supervisor_zone_assignments')->whereIn('zone_id', $fixture['zones'])->count())->toBe($mode === 'renew' ? 2 : 1);
    } finally {
        $contender?->stop(0);
        $leader?->stop(0);
        if ($fixture !== null) {
            $db->transaction(function () use ($db, $fixture): void {
                $actorIds = array_map(fn ($user) => $user->getKey(), $fixture['actors']);
                $userIds = [...$actorIds, ...array_map(fn ($user) => $user->getKey(), $fixture['supervisors'])];
                $db->table('iomdms.audit_logs')->whereIn('actor_user_id', $actorIds)->delete();
                $db->table('iomdms.supervisor_zone_assignments')->whereIn('zone_id', $fixture['zones'])->whereNotNull('renewed_from_assignment_id')->delete();
                $db->table('iomdms.supervisor_zone_assignments')->whereIn('zone_id', $fixture['zones'])->delete();
                $db->table('iomdms.zones')->whereIn('zone_id', $fixture['zones'])->delete();
                $db->table('iomdms.system_users')->whereIn('user_id', $userIds)->delete();
            });
        }
        DB::setDefaultConnection($default);
        DB::purge($db->getName());
    }
})->with(['zone', 'Supervisor', 'duplicate', 'raw zone', 'raw Supervisor', 'renewal']);
