<?php

use App\Distribution\StockCustodySummary;

function summaryCustodyEvidence(?string $owner): array
{
    return ['state' => $owner === 'worker' ? 'with_worker' : 'awaiting_delivery', 'hasUnscopedTransfer' => false,
        'holderKind' => $owner, 'holder' => $owner === null ? null : 'verified-holder',
        'latestTransferAt' => $owner === null ? null : '2026-12-23T08:00:00+05:30'];
}

test('stock cards derive badges and disjoint owner counts from verified NET evidence', function (array $owners, array $pending, string $status, array $expected) {
    $ids = array_map(static fn (int $index): string => 'net-'.$index, array_keys($owners));
    $evidence = array_combine($ids, array_map(summaryCustodyEvidence(...), $owners));
    $pendingById = [];
    foreach ($pending as $index => $type) {
        $pendingById['net-'.$index] = $type;
    }
    $summary = StockCustodySummary::summarize($ids, $evidence, $pendingById, count($ids));

    expect($summary['status'])->toBe($status)
        ->and($summary['counts'])->toBe(array_combine(['company', 'driver', 'worker', 'pending', 'review'], $expected))
        ->and($summary['counts']['company'] + $summary['counts']['driver'] + $summary['counts']['worker'])->toBe(count($ids));
})->with([
    [[null, null], [], 'At Company', [2, 0, 0, 0, 0]],
    [['company', 'company'], [], 'At Company', [2, 0, 0, 0, 0]],
    [[null, null], ['company_to_driver', 'company_to_driver'], 'Pending Driver Confirmation', [2, 0, 0, 2, 0]],
    [[null, null], [0 => 'company_to_driver'], 'Pending Driver Confirmation', [2, 0, 0, 1, 0]],
    [['driver', 'driver'], [], 'With Driver', [0, 2, 0, 0, 0]],
    [['driver', 'driver'], ['driver_to_worker', 'driver_to_worker'], 'Pending Worker Confirmation', [0, 2, 0, 2, 0]],
    [['worker', 'worker'], [], 'With Worker', [0, 0, 2, 0, 0]],
    [[null, 'driver'], [], 'Mixed Custody', [1, 1, 0, 0, 0]],
    [['driver', 'worker'], [], 'Mixed Custody', [0, 1, 1, 0, 0]],
    [[null, 'driver', 'worker'], [0 => 'company_to_driver', 1 => 'driver_to_worker'], 'Mixed Custody', [1, 1, 1, 2, 0]],
]);

test('an offer never replaces its sender as the current owner and unrelated pending NETs are ignored', function () {
    $summary = StockCustodySummary::summarize(['a', 'a'], ['a' => summaryCustodyEvidence(null)],
        ['a' => 'company_to_driver', 'another-stock-net' => 'driver_to_worker'], 1);

    expect($summary['counts'])->toBe(['company' => 1, 'driver' => 0, 'worker' => 0, 'pending' => 1, 'review' => 0])
        ->and($summary['status'])->toBe('Pending Driver Confirmation');
});

test('missing and inconsistent evidence is flagged without inventing company ownership', function (array $state, array $pending) {
    $summary = StockCustodySummary::summarize(['a'], ['a' => $state], $pending, 1);
    expect($summary['status'])->toBe('Needs Review');
})->with([
    [[], []],
    [array_replace(summaryCustodyEvidence(null), ['state' => 'needs_review']), []],
    [array_replace(summaryCustodyEvidence(null), ['hasUnscopedTransfer' => true]), []],
    [summaryCustodyEvidence('worker'), ['a' => 'driver_to_worker']],
]);

test('a completed manufacturing status cannot imply that the Worker owns the NET', function () {
    $state = array_replace(summaryCustodyEvidence('driver'), ['status' => 'completed', 'progress_percent' => 100]);
    expect(StockCustodySummary::summarize(['a'], ['a' => $state], [], 1)['status'])->toBe('With Driver');
});

test('NETs held by different verified Drivers remain mixed custody', function () {
    $evidence = ['a' => array_replace(summaryCustodyEvidence('driver'), ['holder' => 'driver-a']),
        'b' => array_replace(summaryCustodyEvidence('driver'), ['holder' => 'driver-b'])];
    $summary = StockCustodySummary::summarize(['a', 'b'], $evidence, [], 2);
    expect($summary['status'])->toBe('Mixed Custody')->and($summary['counts']['driver'])->toBe(2);
});

test('incomplete NET inventories are flagged while retaining only actual owner counts', function () {
    $summary = StockCustodySummary::summarize(['a'], ['a' => summaryCustodyEvidence(null)], [], 2);
    expect($summary['status'])->toBe('Needs Review')->and($summary['counts']['company'])->toBe(1);
    expect(StockCustodySummary::summarize([], [], [], 0)['status'])->toBe('Needs Review');
});
