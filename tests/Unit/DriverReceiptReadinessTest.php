<?php

use App\Distribution\DriverReceiptReadiness;

function routeReceiptHeader(string $status = 'completed', string $id = 'offer'): object
{
    return (object) ['handover_id' => $id, 'status' => $status, 'receiver_confirmed_at' => '2026-12-23 10:00:00+05:30', 'receiver_confirmed_by' => 'driver'];
}

function routeReceiptLine(string $outcome = 'transferred', string $id = 'offer'): object
{
    return (object) ['handover_id' => $id, 'verification_required' => true, 'verified_by' => 'driver',
        'verified_at' => '2026-12-23 10:00:00+05:30', 'outcome' => $outcome, 'missing' => $outcome === 'not_transferred'];
}

test('finalized full and partial Company receipts are ready even with explicitly unreceived NETs', function () {
    expect(DriverReceiptReadiness::ready([routeReceiptHeader()], [routeReceiptLine()], 'driver'))->toBeTrue()
        ->and(DriverReceiptReadiness::ready([routeReceiptHeader('partial')], [routeReceiptLine(), routeReceiptLine('not_transferred')], 'driver'))->toBeTrue()
        ->and(DriverReceiptReadiness::ready([routeReceiptHeader('failed')], [routeReceiptLine('not_transferred')], 'driver'))->toBeTrue();
});

test('pending unconfirmed or unresolved Company receipts block readiness', function (array $header, array $line) {
    expect(DriverReceiptReadiness::ready([(object) array_replace((array) routeReceiptHeader(), $header)], [(object) array_replace((array) routeReceiptLine(), $line)], 'driver'))->toBeFalse();
})->with([
    [['status' => 'pending'], []], [['receiver_confirmed_at' => null], []], [['receiver_confirmed_by' => 'another-driver'], []],
    [[], ['outcome' => 'pending']], [[], ['verified_at' => null]], [[], ['verified_by' => 'another-driver']], [[], ['verification_required' => false]], [[], ['missing' => true]],
]);

test('empty offers missing lines and a separate pending corrective offer stay disabled', function () {
    expect(DriverReceiptReadiness::ready([], [], 'driver'))->toBeFalse()
        ->and(DriverReceiptReadiness::ready([routeReceiptHeader()], [], 'driver'))->toBeFalse()
        ->and(DriverReceiptReadiness::ready([routeReceiptHeader('partial'), routeReceiptHeader('pending', 'corrective')], [routeReceiptLine(), routeReceiptLine('not_transferred')], 'driver'))->toBeFalse();
});
