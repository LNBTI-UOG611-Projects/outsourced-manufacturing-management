<?php

namespace App\Distribution;

final class StockCustodySummary
{
    /**
     * @param  list<string>  $itemIds
     * @param  array<string, array<string, mixed>>  $evidence
     * @param  array<string, string>  $pending
     * @return array{status: string, counts: array{company: int, driver: int, worker: int, pending: int, review: int}}
     */
    public static function summarize(array $itemIds, array $evidence, array $pending, int $quantity): array
    {
        $counts = ['company' => 0, 'driver' => 0, 'worker' => 0, 'pending' => 0, 'review' => 0];
        $pendingDriver = $pendingWorker = 0;
        $custodians = [];
        $needsReview = $quantity < 1 || count(array_unique($itemIds)) !== $quantity;
        foreach (array_unique($itemIds) as $id) {
            $state = $evidence[$id] ?? null;
            $owner = null;
            if ($state !== null && ($state['state'] ?? 'needs_review') !== 'needs_review'
                && ($state['hasUnscopedTransfer'] ?? true) === false && array_key_exists('holderKind', $state)) {
                $owner = match ($state['holderKind']) {
                    'company', 'driver', 'worker' => is_string($state['holder'] ?? null) && $state['holder'] !== '' ? $state['holderKind'] : null,
                    null => array_key_exists('holder', $state) && array_key_exists('latestTransferAt', $state)
                        && $state['holder'] === null && $state['latestTransferAt'] === null ? 'company' : null,
                    default => null,
                };
            }
            if ($owner === null) {
                $counts['review']++;
                $needsReview = true;
            } else {
                $counts[$owner]++;
                $custodians[$owner === 'company' ? 'company' : $owner.':'.$state['holder']] = true;
            }
            if (isset($pending[$id])) {
                $counts['pending']++;
                if ($pending[$id] === 'company_to_driver' && $owner === 'company') {
                    $pendingDriver++;
                } elseif ($pending[$id] === 'driver_to_worker' && $owner === 'driver') {
                    $pendingWorker++;
                } else {
                    $needsReview = true;
                }
            }
        }
        $owners = count($custodians);
        $status = match (true) {
            $needsReview => 'Needs Review',
            $owners > 1 => 'Mixed Custody',
            $pendingWorker > 0 => 'Pending Worker Confirmation',
            $pendingDriver > 0 => 'Pending Driver Confirmation',
            $counts['worker'] === $quantity => 'With Worker',
            $counts['driver'] === $quantity => 'With Driver',
            default => 'At Company',
        };

        return ['status' => $status, 'counts' => $counts];
    }
}
