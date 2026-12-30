<?php

// This standalone participant is executed only by the PostgreSQL concurrency tests.
use App\Http\Middleware\EnforceActiveAccountSession;
use App\Manufacturing\GenerateStockItems;
use App\Models\Stock;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(ConsoleKernel::class)->bootstrap();

if (! $app->environment('testing') || DB::connection()->getDriverName() !== 'pgsql' ||
    DB::connection()->getDatabaseName() !== 'iomdms_test' || DB::scalar('SELECT current_database()') !== 'iomdms_test') {
    fwrite(STDERR, "Invalid allocation test database.\n");
    exit(1);
}

$payload = json_decode(fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 09:00:00', Stock::BUSINESS_TIMEZONE));
DB::statement("SET statement_timeout = '25s'");
echo 'pid:'.DB::scalar('SELECT pg_backend_pid()').PHP_EOL;
flush();

try {
    if ($payload['hold']) {
        DB::beginTransaction();
    }
    $outcome = match ($payload['operation']) {
        'allocate' => allocateWithApplication($payload),
        'edit', 'cancel', 'price', 'price_other', 'deactivation' => sendApplicationRequest($app->make(HttpKernel::class), $payload),
        'remove', 'reduce', 'unavailable', 'approve' => mutateAsWorkforceParticipant($payload),
    };
    echo 'outcome:'.json_encode($outcome, JSON_THROW_ON_ERROR).PHP_EOL;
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

function allocateWithApplication(array $payload): array
{
    try {
        app(GenerateStockItems::class)->generate(
            User::findOrFail($payload['supervisor']), $payload['stock'], $payload['expected'],
            [['net_type_id' => $payload['net'], 'quantity' => 3]],
            [$payload['net'] => $payload['estimate']],
        );

        return ['status' => 201, 'errors' => []];
    } catch (ValidationException $exception) {
        return ['status' => 422, 'errors' => array_keys($exception->errors())];
    }
}

function sendApplicationRequest(HttpKernel $kernel, array $payload): array
{
    $operation = $payload['operation'];
    $header = '/supervisor/weekly-stock/'.$payload['stock'];
    $catalog = '/manager/net-types/'.$payload['net'];
    [$method, $url, $input, $userId] = match ($operation) {
        'edit' => ['PATCH', $header, [...$payload['expected'], 'planned_quantity' => 4], $payload['supervisor']],
        'cancel' => ['POST', $header.'/cancel', [], $payload['supervisor']],
        'price', 'price_other' => ['PATCH', $catalog, ['unit_mfg_price' => $operation === 'price' ? '99.95' : '110.00', 'expected_unit_mfg_price' => $payload['estimate']], $payload['manager']],
        'deactivation' => ['PATCH', $catalog.'/status', ['status' => 'inactive'], $payload['manager']],
    };
    $actor = User::findOrFail($userId);
    session()->put(EnforceActiveAccountSession::FIRST_FACTOR_KEY, $actor->sessionFingerprint());
    Auth::guard('web')->login($actor);
    $session = app('session')->driver();
    $session->save();
    $cookie = (string) config('session.cookie');
    $encryptedSession = app('encrypter')->encrypt(
        CookieValuePrefix::create($cookie, app('encrypter')->getKey()).$session->getId(), false,
    );
    $response = $kernel->handle(Request::create($url, $method, cookies: [$cookie => $encryptedSession], server: [
        'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json',
    ], content: json_encode($input, JSON_THROW_ON_ERROR)));

    return ['status' => $response->getStatusCode(), 'errors' => array_keys(json_decode((string) $response->getContent(), true)['errors'] ?? [])];
}

function mutateAsWorkforceParticipant(array $payload): array
{
    return DB::transaction(function () use ($payload): array {
        $worker = $payload['expected']['outside_worker_id'];
        $week = $payload['expected']['week_start_date'];
        DB::table('iomdms.outside_workers')->where('user_id', $worker)->lock('FOR NO KEY UPDATE')->first(['user_id']);
        $usage = DB::table('iomdms.stocks as stock')->join('iomdms.stock_items as item', 'item.stock_id', '=', 'stock.stock_id')
            ->where('stock.outside_worker_id', $worker)->where('stock.week_start_date', $week)
            ->where('stock.status', '<>', 'cancelled')->count();
        if ($usage > 0) {
            return ['status' => 409, 'errors' => ['existing_commitments']];
        }

        $skill = DB::table('iomdms.worker_qualifications')->where('outside_worker_id', $worker)->where('net_type_id', $payload['net']);
        $requests = DB::table('iomdms.availability_requests');
        match ($payload['operation']) {
            'remove' => $skill->delete(),
            'reduce' => $skill->update(['weekly_capacity' => 2]),
            'unavailable' => $requests->insert([
                'outside_worker_id' => $worker, 'week_start_date' => $week, 'requested_capacity_percent' => 0, 'status' => 'approved',
            ]),
            'approve' => $requests->where('outside_worker_id', $worker)->where('week_start_date', $week)
                ->where('status', 'pending')->update(['status' => 'approved']),
        };

        return ['status' => 200, 'errors' => []];
    });
}
