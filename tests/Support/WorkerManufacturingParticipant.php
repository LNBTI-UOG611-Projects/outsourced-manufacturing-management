<?php

use App\Manufacturing\RecordWorkerProgress;
use App\Models\Stock;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('testing') || DB::connection()->getDriverName() !== 'pgsql'
    || DB::connection()->getDatabaseName() !== 'iomdms_test' || DB::scalar('SELECT current_database()') !== 'iomdms_test') {
    exit(1);
}

$data = json_decode(fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 12:01:00', Stock::BUSINESS_TIMEZONE));
DB::statement("SET statement_timeout = '15s'");
echo 'pid:'.DB::scalar('SELECT pg_backend_pid()').PHP_EOL;
flush();

try {
    $changed = app(RecordWorkerProgress::class)->record($data['worker'], $data['item'], $data['sections'], $data['expected']);
    echo 'result:'.json_encode(['saved' => $changed], JSON_THROW_ON_ERROR).PHP_EOL;
} catch (ValidationException $exception) {
    echo 'result:'.json_encode(['errors' => array_keys($exception->errors())], JSON_THROW_ON_ERROR).PHP_EOL;
}
