<?php

use App\Distribution\ReceiverVerification;
use App\Distribution\TransferOperation;

test('in-journey company offers can be received by the assigned Driver without a Worker visit', function (TransferOperation $operation, string $status) {
    expect(ReceiverVerification::journeyReceiptMatches($operation,
        (object) ['route_stop_visit_id' => null, 'from_user_id' => 'supervisor', 'to_user_id' => 'driver'],
        (object) ['status' => $status, 'visit_id' => $status === 'arrived' ? 'visit' : null], 'driver'))->toBeTrue();
})->with([TransferOperation::Dispatch, TransferOperation::Continue])->with(['pending', 'arrived']);

test('Worker receipt requires arrival at the exact visit and the assigned sending Driver', function (array $headerChanges, array $stopChanges, bool $expected) {
    expect(ReceiverVerification::journeyReceiptMatches(TransferOperation::Deliver,
        (object) array_replace(['route_stop_visit_id' => 'visit', 'from_user_id' => 'driver', 'to_user_id' => 'worker'], $headerChanges),
        (object) array_replace(['status' => 'arrived', 'visit_id' => 'visit'], $stopChanges), 'driver'))->toBe($expected);
})->with([
    [[], [], true], [['from_user_id' => 'another-driver'], [], false],
    [['route_stop_visit_id' => 'another-visit'], [], false], [['route_stop_visit_id' => null], ['visit_id' => null], false],
    [[], ['status' => 'pending'], false], [[], ['status' => 'completed'], false],
]);

test('company receipt rejects a different Driver a Worker-scoped visit or a closed stop', function (array $headerChanges, string $status) {
    expect(ReceiverVerification::journeyReceiptMatches(TransferOperation::Dispatch,
        (object) array_replace(['route_stop_visit_id' => null, 'from_user_id' => 'supervisor', 'to_user_id' => 'driver'], $headerChanges),
        (object) ['status' => $status, 'visit_id' => null], 'driver'))->toBeFalse();
})->with([
    [['to_user_id' => 'another-driver'], 'pending'], [['route_stop_visit_id' => 'visit'], 'arrived'],
    [[], 'completed'], [[], 'skipped'],
]);

test('initial stock must match its delivery week while evidence-backed unused redispatch remains supported', function (string $classification, string $week, bool $expected) {
    expect(ReceiverVerification::dispatchPeriodMatches($week, '2026-12-07', $classification))->toBe($expected);
})->with([
    ['initial_dispatch', '2026-12-07', true], ['initial_dispatch', '2026-11-30', false],
    ['unused_redispatch', '2026-11-30', true], ['unknown', '2026-12-07', false],
]);
