<?php

use App\Manufacturing\DeliveryStockUsage;

test('empty weekly usage leaves all capacity unreserved', function () {
    expect(DeliveryStockUsage::summarize(collect(), collect(), collect()))
        ->toBe(['usage' => [], 'used' => 0, 'maximum' => null, 'blocked' => null]);
});

test('typed plans reserve quantity while cancelled empty plans release it', function () {
    $stocks = collect([
        (object) ['stock_id' => 'plan-a', 'net_type_id' => 'net-a', 'planned_quantity' => 12, 'status' => 'planned'],
        (object) ['stock_id' => 'assigned-a', 'net_type_id' => 'net-a', 'planned_quantity' => 8, 'status' => 'nets_assigned'],
        (object) ['stock_id' => 'cancelled', 'net_type_id' => 'net-b', 'planned_quantity' => 10, 'status' => 'cancelled'],
    ]);
    $items = collect(['assigned-a' => collect([(object) ['net_type_id' => 'net-a', 'quantity' => 8]])]);

    expect(DeliveryStockUsage::summarize($stocks, $items, collect()))
        ->toBe(['usage' => ['net-a' => 20], 'used' => 20, 'maximum' => null, 'blocked' => null]);
});

test('legacy mixed item groups count each net type without inventing a typed plan', function () {
    $stocks = collect([(object) ['stock_id' => 'legacy', 'net_type_id' => null, 'planned_quantity' => 9, 'status' => 'in_progress']]);
    $items = collect(['legacy' => collect([
        (object) ['net_type_id' => 'net-a', 'quantity' => 4],
        (object) ['net_type_id' => 'net-b', 'quantity' => 5],
    ])]);

    expect(DeliveryStockUsage::summarize($stocks, $items, collect()))
        ->toBe(['usage' => ['net-a' => 4, 'net-b' => 5], 'used' => 9, 'maximum' => null, 'blocked' => null]);
});

test('ambiguous allocations still block planning after batching', function (string $case, string $message) {
    $stocks = collect([(object) ['stock_id' => 'stock', 'net_type_id' => $case === 'legacy_draft' ? null : 'net-a', 'planned_quantity' => 5, 'status' => $case === 'cancelled_items' ? 'cancelled' : 'nets_assigned']]);
    $items = $case === 'legacy_draft' ? collect() : collect(['stock' => collect([(object) [
        'net_type_id' => $case === 'mixed_type' ? 'net-b' : 'net-a', 'quantity' => $case === 'wrong_count' ? 4 : 5,
    ]])]);

    expect(DeliveryStockUsage::summarize($stocks, $items, collect())['blocked'])->toBe($message);
})->with([
    ['cancelled_items', 'Existing cancelled stock contains items and needs review.'],
    ['wrong_count', 'Existing stock items need review before further planning.'],
    ['mixed_type', 'Existing stock items need review before further planning.'],
    ['legacy_draft', 'An overlapping legacy draft needs a Net Type before more stock can be planned.'],
]);

test('approved quantity limits use the lowest overlapping limit', function () {
    $requests = collect([
        (object) ['week_start_date' => '2026-12-21', 'request_type' => 'quantity_change', 'requested_qty' => 25],
        (object) ['week_start_date' => '2026-12-28', 'request_type' => 'quantity_change', 'requested_qty' => 18],
    ]);

    expect(DeliveryStockUsage::summarize(collect(), collect(), $requests))
        ->toBe(['usage' => [], 'used' => 0, 'maximum' => 18, 'blocked' => null]);
});

test('conflicting and unavailable decisions remain blocked', function (bool $unavailable, string $message) {
    $requests = collect([
        (object) ['week_start_date' => '2026-12-28', 'request_type' => 'quantity_change', 'requested_qty' => 25],
        (object) ['week_start_date' => '2026-12-28', 'request_type' => $unavailable ? 'unavailable' : 'quantity_change', 'requested_qty' => null],
    ]);

    expect(DeliveryStockUsage::summarize(collect(), collect(), $requests)['blocked'])->toBe($message);
})->with([
    [false, 'Resolve conflicting approved availability decisions first.'],
    [true, 'This Worker is unavailable for this delivery week.'],
]);
