<?php

use App\Http\Middleware\EnforceActiveAccountSession;
use App\Models\User;
use App\Zones\AssignmentPeriod;
use App\Zones\ManageZones;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('testing') || DB::connection()->getDriverName() !== 'pgsql' || DB::scalar('SELECT current_database()') !== 'iomdms_test') {
    throw new RuntimeException('Zone concurrency requires the verified iomdms_test database.');
}
$payload = json_decode(fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
config(['filesystems.disks.local.root' => $payload['photo_root']]);
Storage::forgetDisk('local');
DB::statement("SET statement_timeout = '20s'");
$actor = User::findOrFail($payload['actor']);
$session = app('session')->driver();
$session->start();
$session->put(EnforceActiveAccountSession::FINGERPRINT_KEY, $actor->sessionFingerprint());
$request = Request::create('/', 'POST');
$request->setLaravelSession($session);
$request->setUserResolver(fn () => $actor);
echo 'pid:'.DB::scalar('SELECT pg_backend_pid()').PHP_EOL;
flush();
try {
    if ($payload['hold']) {
        DB::beginTransaction();
    }
    try {
        $to = CarbonImmutable::parse(AssignmentPeriod::today())->addDays(7)->toDateString();
        if (($payload['mode'] ?? '') === 'raw') {
            $id = DB::table('iomdms.supervisor_zone_assignments')->insertGetId(['manager_id' => $actor->getKey(), 'supervisor_id' => $payload['supervisor'], 'zone_id' => $payload['zone'], 'effective_from' => AssignmentPeriod::today(), 'effective_to' => $to, 'status' => 'active'], 'assignment_id');
        } elseif (($payload['mode'] ?? '') === 'renew') {
            $parent = DB::table('iomdms.supervisor_zone_assignments')->selectRaw('*, xmin::text as version')->where('assignment_id', $payload['parent'])->firstOrFail();
            $id = app(ManageZones::class)->renew($request, $payload['zone'], $parent->assignment_id, ['expected_version' => $parent->version, 'effective_to' => $to]);
        } else {
            $id = app(ManageZones::class)->assign($request, $payload['zone'], ['supervisor_id' => $payload['supervisor'], 'effective_from' => AssignmentPeriod::today(), 'effective_to' => $to]);
        }
        $result = ['status' => 201, 'id' => $id];
    } catch (ValidationException $exception) {
        $result = ['status' => 422, 'errors' => array_keys($exception->errors())];
    } catch (QueryException $exception) {
        if (($payload['mode'] ?? '') !== 'raw' || $exception->getCode() !== '23P01') {
            throw $exception;
        }
        $result = ['status' => 422, 'errors' => ['database_overlap']];
    }
    echo 'outcome:'.json_encode($result, JSON_THROW_ON_ERROR).PHP_EOL;
    flush();
    if ($payload['hold']) {
        if (trim((string) fgets(STDIN)) !== 'commit') {
            throw new RuntimeException('Missing transaction release signal.');
        }
        DB::commit();
    }
} finally {
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
}
