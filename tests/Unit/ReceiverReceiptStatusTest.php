<?php

use App\Distribution\ReceiverVerification;

test('receipt status reflects only receiver-confirmed NET counts', function (int $offered, int $received, string $status) {
    expect(ReceiverVerification::receiptStatus($offered, $received))->toBe($status);
})->with([[3, 3, 'completed'], [3, 1, 'partial'], [3, 0, 'failed'], [1, 1, 'completed']]);

test('invalid receipt counts cannot create a misleading custody status', function (int $offered, int $received) {
    expect(fn () => ReceiverVerification::receiptStatus($offered, $received))->toThrow(InvalidArgumentException::class);
})->with([[0, 0], [2, -1], [2, 3]]);
