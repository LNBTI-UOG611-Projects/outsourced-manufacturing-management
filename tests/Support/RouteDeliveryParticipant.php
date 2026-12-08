<?php

use App\Distribution\StockHandover;
use App\Distribution\TransferOperation;
use App\Manufacturing\ManufacturingVerification;
use App\Manufacturing\RecordWorkerProgress;
use App\Models\Stock;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

require dirname(__DIR__, 2).'/vendor/autoload.php';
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
        'visit' => app(StockHandover::class)->visit(...$data['args']),
        'transfer' => app(StockHandover::class)->transfer(...$data['args']),
        'progress' => ['saved' => app(RecordWorkerProgress::class)->record(...$data['args'])],
        'verify' => ['saved' => app(ManufacturingVerification::class)->verify(...$data['args'])],
        'change_zone' => ['saved' => DB::transaction(function () use ($data): bool {
            [$supervisor, $zone, $assignment] = $data['args'];
            DB::table('iomdms.supervisors')->where('user_id', $supervisor)->lockForUpdate()->firstOrFail();
            DB::table('iomdms.zones')->where('zone_id', $zone)->lockForUpdate()->firstOrFail();

            return DB::table('iomdms.supervisor_zone_assignments')->where('assignment_id', $assignment)
                ->update(['status' => 'cancelled']) === 1;
        })],
    };
    $result = ['saved' => $call['saved']];
} catch (ValidationException $exception) {
    $result = ['errors' => array_keys($exception->errors())];
} catch (HttpExceptionInterface $exception) {
    $result = ['http' => $exception->getStatusCode()];
}
echo 'result:'.json_encode($result, JSON_THROW_ON_ERROR).PHP_EOL;
