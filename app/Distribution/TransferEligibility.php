<?php

namespace App\Distribution;

use App\Manufacturing\HandoverManufacturing;
use Carbon\CarbonImmutable;
use stdClass;

final class TransferEligibility
{
    /**
     * @param  array<string, mixed>  $custody
     * @return array{status: string, progress: int, completed_at: ?string, classification: string}|null
     */
    public static function snapshot(TransferOperation $operation, stdClass $item, array $custody, string $assignment, string $driver, CarbonImmutable $time): ?array
    {
        if ($custody['state'] === 'needs_review' || $custody['hasUnscopedTransfer']
            || ($custody['latestTransferAt'] !== null && CarbonImmutable::parse($custody['latestTransferAt'])->greaterThanOrEqualTo($time))) {
            return null;
        }
        $withDriver = $custody['holderKind'] === 'driver' && $custody['holder'] === $driver && $custody['holdingAssignment'] === $assignment;
        $withCompany = $custody['holderKind'] === 'company';
        $class = match ($operation) {
            TransferOperation::Dispatch => match (true) {
                $item->status !== 'planned' => null,
                $custody['latestTransferAt'] === null => 'initial_dispatch',
                $withCompany && $custody['receiptClass'] === 'unused_stock' => 'unused_redispatch',
                default => null,
            },
            TransferOperation::Continue => $withCompany && $item->status !== 'completed'
                && in_array($custody['receiptClass'], ['incomplete_manufacturing', 'undelivered_continuation'], true)
                    ? 'incomplete_continuation' : null,
            TransferOperation::Deliver => $withDriver && $custody['dispatchAssignment'] === $assignment && $custody['deliveredAt'] === null
                && ($item->status === 'planned' || ($item->status === 'in_progress' && $custody['dispatchClass'] === 'incomplete_continuation'))
                    ? 'worker_delivery' : null,
            TransferOperation::Collect => $custody['holderKind'] === 'worker' && $custody['holder'] === $item->outside_worker_id && $custody['deliveredAt'] !== null
                ? ($item->status === 'completed' ? 'completed_manufacturing' : 'incomplete_manufacturing') : null,
            TransferOperation::Receive => ! $withDriver ? null : match ($custody['collectionClass']) {
                'completed_manufacturing' => $item->status === 'completed' ? 'completed_manufacturing' : null,
                'incomplete_manufacturing' => $item->status !== 'completed' ? 'incomplete_manufacturing' : null,
                default => $custody['deliveredAt'] !== null || $custody['dispatchAssignment'] !== $assignment ? null
                    : ($custody['dispatchClass'] === 'incomplete_continuation' ? 'undelivered_continuation' : ($item->status === 'planned' ? 'unused_stock' : null)),
            },
        };
        if ($class === null) {
            return null;
        }
        $snapshot = HandoverManufacturing::snapshot($item, $class, $time);
        if ($snapshot !== null && $operation === TransferOperation::Collect && $snapshot['completed_at'] !== null
            && CarbonImmutable::parse($snapshot['completed_at'])->lessThan(CarbonImmutable::parse($custody['deliveredAt']))) {
            return null;
        }
        $prior = match ($operation) {
            TransferOperation::Dispatch, TransferOperation::Continue => $custody['receiptSnapshot'],
            TransferOperation::Deliver => $custody['dispatchSnapshot'],
            TransferOperation::Receive => $custody['collectionSnapshot'] ?? $custody['dispatchSnapshot'],
            TransferOperation::Collect => null,
        };

        return $snapshot !== null && ($prior === null || HandoverManufacturing::same($prior, $snapshot)) ? $snapshot : null;
    }
}
