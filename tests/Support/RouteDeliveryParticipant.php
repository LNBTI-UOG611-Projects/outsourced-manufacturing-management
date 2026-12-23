<?php

use App\Distribution\ReceiverVerification;
use App\Distribution\StockHandover;
use App\Distribution\TransferOperation;
use App\Manufacturing\ManufacturingVerification;
use App\Manufacturing\ProductionMonitoring;
use App\Manufacturing\RecordWorkerProgress;
use App\Models\Stock;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

require dirname(__DIR__, 2).'/vendor/autoload.php';
require_once __DIR__.'/ReceiverCustodyFixtures.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('testing') || DB::connection()->getDriverName() !== 'pgsql'
    || DB::connection()->getDatabaseName() !== 'iomdms_test' || DB::scalar('SELECT current_database()') !== 'iomdms_test') {
    exit(1);
}

$data = json_decode(fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
if ($data['operation'] === 'transfer') {
    $operation = TransferOperation::from(array_pop($data['args']));
    $data['args'][] = $operation;
}
CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 12:05:00', Stock::BUSINESS_TIMEZONE));
DB::statement("SET statement_timeout = '15s'");
echo 'pid:'.DB::scalar('SELECT pg_backend_pid()').PHP_EOL;
flush();

try {
    $call = match ($data['operation']) {
        'confirm' => app(ReceiverVerification::class)->confirm(
            custodySessionRequest($data['args'][0])->merge(['confirmed' => true, 'received_ids' => $data['args'][2]]), $data['args'][1]),
        'visit' => app(StockHandover::class)->visit(...$data['args']),
        'transfer' => receiverVerifiedTransfer(...$data['args']),
        'progress' => ['saved' => app(RecordWorkerProgress::class)->record(...$data['args'])],
        'verify' => ['saved' => app(ManufacturingVerification::class)->verify(...$data['args'])],
        'read_history' => (function (string $item, int $boundary): array {
            $monitoring = app(ProductionMonitoring::class);
            $read = fn () => array_intersect_key($monitoring->detail($item, null), array_flip(['custody', 'transfers']));
            $snapshot = $monitoring->snapshot(function () use ($read, $boundary): array {
                $before = $read();
                echo 'snapshot:'.$before['custody']['holderKind'].PHP_EOL;
                flush();
                DB::select('SELECT pg_advisory_xact_lock(?::bigint)', [$boundary]);

                return [$before, $read()];
            });
            $latest = $monitoring->snapshot($read);

            return ['before' => $snapshot[0]['custody']['holderKind'], 'same_snapshot' => $snapshot[0] === $snapshot[1],
                'after' => $latest['custody']['holderKind'], 'new_line' => $latest['transfers']['total'] === $snapshot[0]['transfers']['total'] + 1];
        })(...$data['args']),
        'change_zone' => ['saved' => DB::transaction(function () use ($data): bool {
            [$supervisor, $zone, $assignment] = $data['args'];
            DB::table('iomdms.supervisors')->where('user_id', $supervisor)->lockForUpdate()->firstOrFail();
            DB::table('iomdms.zones')->where('zone_id', $zone)->lockForUpdate()->firstOrFail();

            return DB::table('iomdms.supervisor_zone_assignments')->where('assignment_id', $assignment)
                ->update(['status' => 'cancelled', 'cancelled_by' => DB::raw('manager_id'), 'cancelled_at' => DB::raw("effective_from::timestamp AT TIME ZONE 'Asia/Colombo'"), 'cancellation_reason' => 'Synthetic concurrent assignment cancellation.']) === 1;
        })],
    };
    $result = $data['operation'] === 'read_history' ? $call : ['saved' => $call['saved']];
} catch (ValidationException $exception) {
    $result = ['errors' => array_keys($exception->errors())];
} catch (HttpExceptionInterface $exception) {
    $result = ['http' => $exception->getStatusCode()];
}
echo 'result:'.json_encode($result, JSON_THROW_ON_ERROR).PHP_EOL;
