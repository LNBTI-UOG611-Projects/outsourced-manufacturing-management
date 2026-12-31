<?php

use App\Actions\StaffOnboarding;
use App\BusinessClock;
use App\Http\Controllers\WeeklyCapacityRequestController;
use App\Http\Middleware\EnforceActiveAccountSession;
use App\Manufacturing\CapacityPercentage;
use App\Manufacturing\DeliveryStockPlanning;
use App\Manufacturing\WeeklyStockWorkforce;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\RecordNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

// Explicit local-only rollback check, never part of automatic database-reset tests.
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->loadEnvironmentFrom('.env');
$app->make(Kernel::class)->bootstrap();
$db = DB::connection();
$settings = $db->getConfig();
if (! app()->environment('local') || $settings['host'] !== '127.0.0.1' || (string) $settings['port'] !== '5432'
    || $settings['database'] !== 'iomdms' || $db->scalar('SELECT current_database()') !== 'iomdms'
    || $db->scalar('SELECT host(inet_server_addr())') !== '127.0.0.1') {
    throw new RuntimeException('Only verified local iomdms permits this opt-in rollback check.');
}
$snapshot = function () use ($db): array {
    $result = [];
    foreach ($db->select("SELECT tablename FROM pg_tables WHERE schemaname='iomdms' ORDER BY tablename") as $table) {
        $rows = $db->table('iomdms.'.$table->tablename)->get()->map(fn ($row) => json_encode($row, JSON_THROW_ON_ERROR))->sort()->values()->all();
        $result[$table->tablename] = hash('sha256', implode("\n", $rows));
    }

    return $result;
};
$before = $snapshot();
$checks = 0;
$check = function (bool $condition, string $message) use (&$checks): void {
    if (! $condition) {
        throw new RuntimeException($message);
    }
    $checks++;
};
$controller = app(WeeklyCapacityRequestController::class);
$planning = app(DeliveryStockPlanning::class);
$week = $planning->upcoming()['start'];
$today = app(BusinessClock::class)->today();
$workers = User::where('role', 'outside_worker')->get()->filter(fn ($user) => StaffOnboarding::ready($user, 'completed'));
$worker = $workers->first(fn ($user) => ! $db->table('iomdms.availability_requests')->where('outside_worker_id', $user->getKey())
    ->whereDate('week_start_date', $week)->whereIn('status', ['pending', 'approved'])->exists());
if ($worker === null) {
    throw new RuntimeException('No eligible Worker without a live request; no existing requests will be altered.');
}
$other = $workers->first(fn ($user) => $user->getKey() !== $worker->getKey());
$zone = $db->table('iomdms.outside_workers')->where('user_id', $worker->getKey())->value('zone_id');
$supervisors = User::where('role', 'supervisor')->get()->filter(fn ($user) => StaffOnboarding::ready($user, 'completed'));
$workforce = app(WeeklyStockWorkforce::class);
$supervisor = $supervisors->first(fn ($user) => $workforce->currentZone($user->getKey(), $today)['zoneId'] === $zone);
$needsAssignment = $supervisor === null;
$supervisor ??= $supervisors->first(fn ($user) => $workforce->currentZone($user->getKey(), $today)['zoneId'] === null);
if ($other === null || $supervisor === null) {
    throw new RuntimeException('Required eligible local actors unavailable; authorization will not be bypassed.');
}
$request = function (?User $user, array $data = ['confirmed' => true], string $method = 'POST') use ($app): Request {
    $request = Request::create('/worker/weekly-capacity-requests', $method, $data);
    $app->instance('request', $request);
    $request->headers->set('referer', 'http://127.0.0.1:8019/worker/weekly-capacity-requests');
    $request->headers->set('X-Inertia', 'true');
    $session = new Store('rollback-check', new ArraySessionHandler(120));
    $session->start();
    if ($user !== null) {
        $session->put(EnforceActiveAccountSession::FINGERPRINT_KEY, $user->sessionFingerprint());
    }
    $request->setLaravelSession($session);
    $request->setUserResolver(fn () => $user);

    return $request;
};
$denied = function (callable $operation) use ($check): void {
    try {
        $operation();
        throw new RuntimeException('Expected a Pending-only validation denial.');
    } catch (ValidationException) {
        $check(true, 'validation denial');
    }
};
$scenario = function (callable $operation) use ($db): void {
    $db->beginTransaction();
    try {
        $operation();
    } finally {
        $db->rollBack();
    }
};
$make = function (string $percentage = '37.25', ?string $owner = null) use ($db, $worker, $week): string {
    $id = (string) Str::uuid();
    $db->table('iomdms.availability_requests')->insert(['request_id' => $id, 'outside_worker_id' => $owner ?? $worker->getKey(),
        'week_start_date' => $week, 'requested_capacity_percent' => $percentage, 'reason' => 'Temporary rollback-only lifecycle fixture', 'status' => 'pending']);

    return $id;
};
$second = null;
$db->beginTransaction();
try {
    if ($needsAssignment) {
        $unassignedRequest = $request($supervisor, [], 'GET');
        $unassigned = $controller->index($unassignedRequest)->toResponse($unassignedRequest)->getData(true)['props'];
        $check($unassigned['requests']['total'] === 0 && is_string($unassigned['zoneWarning']), 'Unassigned Supervisor must fail closed with an explanation.');
        $db->table('iomdms.supervisor_zone_assignments')->insert(['assignment_id' => (string) Str::uuid(),
            'manager_id' => $db->table('iomdms.managers')->value('user_id'), 'supervisor_id' => $supervisor->getKey(), 'zone_id' => $zone,
            'effective_from' => $today->subDay()->toDateString(), 'effective_to' => $today->addDays(20)->toDateString(), 'status' => 'active']);
    }
    $existingInZone = $db->table('iomdms.availability_requests as capacity')->join('iomdms.outside_workers as worker', 'worker.user_id', '=', 'capacity.outside_worker_id')
        ->where('worker.zone_id', $zone)->pluck('capacity.request_id')->all();
    $authorizedRequest = $request($supervisor, [], 'GET');
    $authorized = $controller->index($authorizedRequest)->toResponse($authorizedRequest)->getData(true)['props'];
    foreach ($existingInZone as $existingId) {
        $check(collect($authorized['requests']['data'])->contains('request_id', $existingId), 'Existing in-zone request missing for authorized Supervisor.');
    }
    $scenario(function () use ($db, $worker, $supervisor, $request, $controller, $check, $week, $zone): void {
        $current = CarbonImmutable::parse($week)->subWeek();
        $outside = $db->table('iomdms.outside_workers')->where('zone_id', '<>', $zone)->value('user_id');
        if ($outside === null) {
            $otherZone = $db->table('iomdms.zones')->where('zone_id', '<>', $zone)->value('zone_id');
            $check(is_string($otherZone), 'A second existing zone is required for the rolled-back fixture.');
            $outside = (string) Str::uuid();
            $db->table('iomdms.system_users')->insert(['user_id' => $outside, 'name' => 'Rollback-only zone isolation fixture',
                'role' => 'outside_worker', 'email' => $outside.'@example.invalid', 'account_status' => 'deactivated',
                'password_hash' => Hash::make(Str::random(64))]);
            $db->table('iomdms.company_staff')->insert(['user_id' => $outside, 'employee_code' => 'ROLLBACK-'.Str::random(12)]);
            $db->table('iomdms.outside_workers')->insert(['user_id' => $outside, 'zone_id' => $otherZone, 'address' => 'Rollback-only location']);
        }
        $check(is_string($outside), 'A second zone is required to verify isolation.');
        $marker = 'Rollback-only capacity listing '.Str::uuid();
        $fixtures = [];
        $add = function (string $date, string $status, string $owner) use ($db, $marker, &$fixtures, $worker): string {
            $id = (string) Str::uuid();
            $db->table('iomdms.availability_requests')->insert(['request_id' => $id, 'outside_worker_id' => $owner,
                'week_start_date' => $date, 'requested_capacity_percent' => '70.00', 'reason' => $marker, 'status' => $status]);
            if ($owner === $worker->getKey()) {
                $fixtures[] = ['id' => $id, 'date' => $date, 'status' => $status];
            }

            return $id;
        };
        $add($current->subWeeks(2)->toDateString(), 'pending', $worker->getKey());
        $add($current->subWeek()->toDateString(), 'approved', $worker->getKey());
        $add($current->toDateString(), 'rejected', $worker->getKey());
        $add($week, 'cancelled', $worker->getKey());
        $add($current->addWeeks(2)->toDateString(), 'pending', $worker->getKey());
        for ($i = 0; $i < 13; $i++) {
            $add($current->subWeeks(3)->toDateString(), 'rejected', $worker->getKey());
        }
        $foreign = $add($week, 'rejected', $outside);
        foreach (['all', 'previous', 'current', 'upcoming'] as $filter) {
            $expected = array_values(array_filter($fixtures, fn ($row) => match ($filter) {
                'previous' => $row['date'] < $current->toDateString(),
                'current' => $row['date'] === $current->toDateString(),
                'upcoming' => $row['date'] === $week,
                default => true,
            }));
            foreach (['all', 'pending', 'approved', 'rejected', 'cancelled'] as $status) {
                $query = $request($supervisor, ['week' => $filter, 'status' => $status, 'search' => $marker], 'GET');
                $props = $controller->index($query)->toResponse($query)->getData(true)['props'];
                $matches = array_filter($expected, fn ($row) => $status === 'all' || $row['status'] === $status);
                $check($props['requests']['total'] === count($matches), 'Zone/week/status filtering mismatch.');
                $check($props['counts']['all'] === count($expected), 'Counts incorrectly depend on status/page.');
                foreach (['pending', 'approved', 'rejected', 'cancelled'] as $countStatus) {
                    $check($props['counts'][$countStatus] === count(array_filter($expected, fn ($row) => $row['status'] === $countStatus)), 'Incorrect filtered status count.');
                }
                $check(! collect($props['requests']['data'])->contains('request_id', $foreign), 'Another zone leaked.');
                $check($props['filters']['week'] === $filter && $props['zoneWarning'] === null, 'Selected week/zone context lost.');
            }
        }
        $query = $request($supervisor, ['week' => 'all', 'search' => $marker, 'page' => 2], 'GET');
        $props = $controller->index($query)->toResponse($query)->getData(true)['props'];
        $check($props['requests']['current_page'] === 2 && count($props['requests']['data']) === 6, 'Pagination dropped history.');
        $check($props['counts']['all'] === 18, 'Counts only describe the current page.');
        $query = $request($supervisor, ['search' => $worker->name], 'GET');
        $props = $controller->index($query)->toResponse($query)->getData(true)['props'];
        $check($props['requests']['total'] >= 18, 'Worker name search failed.');
        $code = $db->table('iomdms.company_staff')->where('user_id', $worker->getKey())->value('employee_code');
        $query = $request($supervisor, ['search' => $code], 'GET');
        $props = $controller->index($query)->toResponse($query)->getData(true)['props'];
        $check($props['requests']['total'] >= 18, 'Worker code search failed.');
    });
    $scenario(function () use ($make, $db, $worker, $other, $supervisor, $request, $controller, $denied, $check, $planning, $week): void {
        $id = $make();
        $original = $db->table('iomdms.availability_requests')->where('request_id', $id)->first();
        foreach ([[$other, 404], [$supervisor, 403], [null, 403]] as [$actor, $status]) {
            try {
                $controller->cancel($request($actor), $id);
                throw new RuntimeException('Unauthorized cancellation accepted.');
            } catch (HttpException $error) {
                $check($error->getStatusCode() === $status, 'Wrong HTTP denial.');
            } catch (RecordNotFoundException) {
                $check($status === 404, 'Wrong ownership denial.');
            }
        }
        $denied(fn () => $controller->cancel($request($worker, ['confirmed' => false]), $id));
        $denied(fn () => $controller->cancel($request($worker, ['confirmed' => true, 'outside_worker_id' => $other->getKey()]), $id));
        $controller->cancel($request($worker), $id);
        $row = $db->table('iomdms.availability_requests')->where('request_id', $id)->first();
        $check($row->status === 'cancelled', 'Pending cancellation failed.');
        $check($row->requested_at === $original->requested_at && $row->requested_capacity_percent === $original->requested_capacity_percent && $row->reason === $original->reason, 'Original fields changed.');
        $check($row->reviewed_by === null && $row->reviewed_at === null, 'Cancellation invented review details.');
        $check($db->table('iomdms.audit_logs')->where('entity_id', $id)->where('actor_user_id', $worker->getKey())->where('action', 'capacity.cancelled')->count() === 1, 'Audit mismatch.');
        $denied(fn () => $controller->cancel($request($worker), $id));
        $historyRequest = $request($worker, [], 'GET');
        $props = $controller->index($historyRequest)->toResponse($historyRequest)->getData(true)['props'];
        $check(collect($props['requests']['data'])->contains(fn ($row) => $row['request_id'] === $id && $row['status'] === 'cancelled'), 'Cancelled history disappeared.');
        $check($props['counts']['cancelled'] === 1, 'Cancelled count incorrect.');
        $check($planning->usage($worker->getKey(), $week)['capacity_percent'] === '100.00', 'Cancelled request affected capacity.');
        $payload = ['week_start_date' => $week, 'requested_capacity_percent' => '50', 'reason' => 'Rollback reapplication after cancellation'];
        $controller->store($request($worker, $payload));
        $check($db->table('iomdms.availability_requests')->where('outside_worker_id', $worker->getKey())->whereDate('week_start_date', $week)->where('status', 'pending')->count() === 1, 'Reapplication failed.');
        $denied(fn () => $controller->store($request($worker, $payload)));
    });
    $scenario(function () use ($make, $db, $worker, $supervisor, $request, $controller, $denied, $check): void {
        $id = $make();
        $controller->cancel($request($worker), $id);
        $denied(fn () => $controller->decide($request($supervisor), $id, 'approved'));
        $row = $db->table('iomdms.availability_requests')->where('request_id', $id)->first();
        $check($row->status === 'cancelled' && $row->reviewed_by === null && $row->reviewed_at === null, 'Approval overwrote cancellation.');
        $check($db->table('iomdms.audit_logs')->where('entity_id', $id)->count() === 1, 'Losing approval wrote history.');
    });
    $scenario(function () use ($make, $db, $worker, $supervisor, $request, $controller, $denied, $check, $planning, $week): void {
        $id = $make('70.00');
        $controller->decide($request($supervisor), $id, 'approved');
        $approved = $db->table('iomdms.availability_requests')->where('request_id', $id)->first();
        $denied(fn () => $controller->cancel($request($worker), $id));
        $row = $db->table('iomdms.availability_requests')->where('request_id', $id)->first();
        $check((array) $row === (array) $approved, 'Cancellation altered approval.');
        $check($row->reviewed_by === $supervisor->getKey() && $row->reviewed_at !== null, 'Review attribution changed.');
        $check($planning->usage($worker->getKey(), $week)['capacity_percent'] === '70.00', 'Approved capacity was withdrawn.');
        $check(CapacityPercentage::effective(25, '70') === 17, 'Capacity floor changed.');
        $check($db->table('iomdms.audit_logs')->where('entity_id', $id)->where('action', 'capacity.cancelled')->count() === 0, 'Losing cancellation wrote history.');
    });
    $scenario(function () use ($make, $db, $worker, $supervisor, $request, $controller, $denied, $check, $planning, $week): void {
        $id = $make('0.00');
        $controller->decide($request($supervisor), $id, 'rejected');
        $denied(fn () => $controller->cancel($request($worker), $id));
        $check($db->table('iomdms.availability_requests')->where('request_id', $id)->value('status') === 'rejected', 'Rejected status changed.');
        $check($planning->usage($worker->getKey(), $week)['capacity_percent'] === '100.00', 'Rejected request affected capacity.');
    });
    $batchWorker = $workers->first(fn ($user) => $user->getKey() !== $worker->getKey()
        && $db->table('iomdms.outside_workers')->where('user_id', $user->getKey())->value('zone_id') === $zone
        && ! $db->table('iomdms.availability_requests')->where('outside_worker_id', $user->getKey())->whereDate('week_start_date', $week)->whereIn('status', ['pending', 'approved'])->exists());
    $check($batchWorker !== null, 'Two eligible Workers without live requests are needed for rollback-only batch fixtures.');
    foreach (['approved', 'rejected'] as $decision) {
        $scenario(function () use ($make, $db, $worker, $batchWorker, $supervisor, $request, $controller, $denied, $check, $planning, $week, $decision): void {
            $ids = [$make('70.00'), $make('0.00', $batchWorker->getKey())];
            $payload = ['confirmed' => true, 'request_ids' => $ids];
            $controller->decideSelected($request($supervisor, $payload), $decision);
            foreach ($ids as $id) {
                $row = $db->table('iomdms.availability_requests')->where('request_id', $id)->first();
                $check($row->status === $decision && $row->reviewed_by === $supervisor->getKey() && $row->reviewed_at !== null, 'Batch review status/attribution incorrect.');
                $check($db->table('iomdms.audit_logs')->where('entity_id', $id)->where('action', 'capacity.'.$decision)->where('actor_user_id', $supervisor->getKey())->count() === 1, 'Batch audit missing or duplicated.');
            }
            $check($planning->usage($worker->getKey(), $week)['capacity_percent'] === ($decision === 'approved' ? '70.00' : '100.00'), 'Batch incorrectly applied capacity.');
            $check($planning->usage($batchWorker->getKey(), $week)['capacity_percent'] === ($decision === 'approved' ? '0.00' : '100.00'), 'Batch zero capacity incorrect.');
            $denied(fn () => $controller->decideSelected($request($supervisor, $payload), $decision));
            $check($db->table('iomdms.audit_logs')->whereIn('entity_id', $ids)->count() === 2, 'Duplicate batch wrote new audits.');
        });
    }
    $scenario(function () use ($make, $db, $worker, $batchWorker, $supervisor, $supervisors, $workforce, $today, $zone, $request, $controller, $denied, $check): void {
        $ids = [$make(), $make('0.00', $batchWorker->getKey())];
        sort($ids, SORT_STRING);
        foreach ([[], [$ids[0], $ids[0]], ['invalid-uuid']] as $invalid) {
            $denied(fn () => $controller->decideSelected($request($supervisor, ['confirmed' => true, 'request_ids' => $invalid]), 'approved'));
        }
        $denied(fn () => $controller->decideSelected($request($supervisor, ['confirmed' => false, 'request_ids' => $ids]), 'approved'));
        try {
            $controller->decideSelected($request($worker, ['confirmed' => true, 'request_ids' => $ids]), 'approved');
            throw new RuntimeException('Worker submitted Supervisor batch.');
        } catch (HttpException $error) {
            $check($error->getStatusCode() === 403, 'Wrong role denial.');
        }
        $foreignSupervisor = $supervisors->first(fn ($user) => ($otherZone = $workforce->currentZone($user->getKey(), $today)['zoneId']) !== null && $otherZone !== $zone);
        $check($foreignSupervisor !== null, 'An authorized Supervisor in the other zone is required.');
        try {
            $controller->decideSelected($request($foreignSupervisor, ['confirmed' => true, 'request_ids' => $ids]), 'approved');
            throw new RuntimeException('Other-zone batch accepted.');
        } catch (RecordNotFoundException|ModelNotFoundException) {
            $check(true, 'Other-zone batch rejected.');
        }
        $secondOwner = User::findOrFail($db->table('iomdms.availability_requests')->where('request_id', $ids[1])->value('outside_worker_id'));
        $controller->cancel($request($secondOwner), $ids[1]);
        $denied(fn () => $controller->decideSelected($request($supervisor, ['confirmed' => true, 'request_ids' => array_reverse($ids)]), 'approved'));
        $first = $db->table('iomdms.availability_requests')->where('request_id', $ids[0])->first();
        $check($first->status === 'pending' && $first->reviewed_by === null && $first->reviewed_at === null, 'Stale second item did not roll back the whole batch.');
        $check($db->table('iomdms.audit_logs')->where('entity_id', $ids[0])->count() === 0, 'Failed batch retained an approval audit.');
        $check($db->table('iomdms.availability_requests')->where('request_id', $ids[1])->value('status') === 'cancelled', 'Batch overwrote cancellation.');
    });
    $scenario(function () use ($make, $db, $batchWorker, $supervisor, $request, $controller, $denied, $check, $week): void {
        $ids = [$make(), $make('50.00', $batchWorker->getKey())];
        sort($ids, SORT_STRING);
        $db->table('iomdms.availability_requests')->where('request_id', $ids[1])->update(['week_start_date' => CarbonImmutable::parse($week)->subWeek()->toDateString()]);
        $denied(fn () => $controller->decideSelected($request($supervisor, ['confirmed' => true, 'request_ids' => $ids]), 'rejected'));
        $check($db->table('iomdms.availability_requests')->whereIn('request_id', $ids)->where('status', 'pending')->count() === 2, 'Historical request caused a partial batch update.');
        $check($db->table('iomdms.audit_logs')->whereIn('entity_id', $ids)->count() === 0, 'Invalid-week batch wrote history.');
    });
    // Keep this operation's enclosing transaction open while the independent
    // connection attempts entry; earlier scenario savepoints were rolled back.
    $overlapping = $make();
    $controller->cancel($request($worker), $overlapping);
    $second = new PDO('pgsql:host=127.0.0.1;port=5432;dbname=iomdms;connect_timeout=5', $settings['username'], $settings['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => true]);
    $second->beginTransaction();
    $check($second->query('SELECT current_database()')->fetchColumn() === 'iomdms', 'Wrong competing connection.');
    $check($second->query('SELECT pg_try_advisory_xact_lock(81219001)')->fetchColumn() === false, 'Concurrent operation was not excluded.');
    $second->rollBack();
} finally {
    $db->rollBack();
    if ($second?->inTransaction()) {
        $second->rollBack();
    }
}
if ($second !== null) {
    $second->beginTransaction();
    $check($second->query('SELECT pg_try_advisory_xact_lock(81219001)')->fetchColumn() === true, 'Transaction lock was not released.');
    $second->rollBack();
}
$check($snapshot() === $before, 'Original domain records changed.');
echo json_encode(['checks_passed' => $checks, 'race_orders' => ['cancel wins: approve rejected', 'approve wins: cancel rejected'],
    'authorized_zone' => $db->table('iomdms.zones')->where('zone_id', $zone)->value('zone_name'), 'existing_in_zone_requests_visible' => count($existingInZone),
    'two_connection_lock_exclusion' => 'passed', 'original_domain_fingerprints_unchanged' => true,
    'migrations' => $db->table('migrations')->count(), 'actual_requests' => $db->table('iomdms.availability_requests')->count()], JSON_PRETTY_PRINT).PHP_EOL;
