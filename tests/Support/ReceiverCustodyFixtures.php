<?php

use App\Distribution\ReceiverVerification;
use App\Distribution\StockHandover;
use App\Distribution\TransferOperation;
use App\Http\Middleware\EnforceActiveAccountSession;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

function custodySessionRequest(string $actor, ?string $fingerprint = null): Request
{
    $user = User::query()->findOrFail($actor);
    $request = Request::create('/', 'POST');
    $session = new Store('custody-test', new ArraySessionHandler(120));
    $session->start();
    $session->put(EnforceActiveAccountSession::FINGERPRINT_KEY, $fingerprint ?? $user->sessionFingerprint());
    $request->setLaravelSession($session);
    $request->setUserResolver(fn (): User => $user);

    return $request;
}

/** @param list<string> $received */
function confirmCustodyOffer(TestCase $test, string $id, User $receiver, array $received): void
{
    CarbonImmutable::setTestNow(CarbonImmutable::now()->addMicrosecond());
    $test->actingAs($receiver)->post(route('stock-receipts.confirm', $id), [
        'confirmed' => true, 'received_ids' => $received, 'not_received_confirmed' => true, 'missing_description' => 'The listed NETs were not physically received in this synthetic handover.',
    ])->assertRedirect()->assertSessionHasNoErrors();
}

/**
 * Establish verified custody for collection/history and lock-contention fixtures.
 * Sender offers and receiver confirmations run as distinct authenticated actors.
 *
 * @param  array<string, string>  $outcomes
 * @return array{id: string, status: string, saved: bool}
 */
function receiverVerifiedTransfer(string $actor, string $assignment, ?string $visit, string $stock,
    string $submission, array $outcomes, ?string $reason, TransferOperation $operation, ?Request $senderRequest = null): array
{
    $requiresReceiver = in_array($operation, [TransferOperation::Dispatch, TransferOperation::Continue, TransferOperation::Deliver], true);
    $offer = app(StockHandover::class)->transfer($actor, $assignment, $visit, $stock, $submission, $outcomes, $reason, $operation,
        $requiresReceiver ? ($senderRequest ?? custodySessionRequest($actor)) : null);
    if (! $requiresReceiver) {
        return $offer;
    }
    $header = DB::table('iomdms.stock_handovers')->where('handover_id', $offer['id'])->firstOrFail();
    if ($header->status === 'pending') {
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMicrosecond());
        $request = custodySessionRequest($header->to_user_id);
        $request->merge(['confirmed' => true, 'not_received_confirmed' => true, 'received_ids' => array_keys($outcomes, 'transferred', true)]);
        $receipt = app(ReceiverVerification::class)->confirm($request, $offer['id']);
        $offer['status'] = $receipt['status'];
    } else {
        $offer['status'] = $header->status;
    }

    return $offer;
}

/** Remove only committed synthetic fixtures after a guarded concurrency test. */
function cleanupReceiverCustodyFixtures(Connection $connection, Closure $cleanup): void
{
    if (! app()->environment('testing') || $connection->getDriverName() !== 'pgsql'
        || $connection->getDatabaseName() !== 'iomdms_test' || $connection->scalar('SELECT current_database()') !== 'iomdms_test') {
        throw new RuntimeException('Receiver fixture cleanup requires the verified isolated iomdms_test database.');
    }
    $connection->transaction(function () use ($connection, $cleanup): void {
        $connection->statement('ALTER TABLE iomdms.stock_handover_items DISABLE TRIGGER guard_receiver_handover_item');
        $connection->statement('ALTER TABLE iomdms.stock_handovers DISABLE TRIGGER guard_receiver_handover');
        $cleanup();
        $connection->statement('ALTER TABLE iomdms.stock_handovers ENABLE TRIGGER guard_receiver_handover');
        $connection->statement('ALTER TABLE iomdms.stock_handover_items ENABLE TRIGGER guard_receiver_handover_item');
    });
}
