<?php

namespace App\Manufacturing;

use stdClass;

final class ProductionMetrics
{
    private int $planned = 0;

    private int $unallocated = 0;

    private int $inconsistentBatches = 0;

    private int $allocated = 0;

    private int $manufactured = 0;

    private int $verified = 0;

    private int $totalProgress = 0;

    private int $awaitingDelivery = 0;

    private int $awaitingCollection = 0;

    private int $awaitingReturn = 0;

    private int $awaitingVerification = 0;

    private int $openDiscrepancies = 0;

    private int $affectedItems = 0;

    private int $custodyIssues = 0;

    private int $cancelled = 0;

    private int $notManufactured = 0;

    private int $partiallyCompleted = 0;

    public function addBatch(stdClass $batch): void
    {
        $this->planned += $batch->planned_quantity;
        if ((int) $batch->item_count === 0 && $batch->status === 'planned') {
            $this->unallocated += $batch->planned_quantity;
        } elseif (! $batch->batch_consistent) {
            $this->inconsistentBatches++;
        }
    }

    public function addItem(stdClass $item, string $custody, bool $qualifiedReceipt): void
    {
        $manufactured = in_array($item->status, ['completed', 'verified'], true);
        $terminalUnfinished = in_array($item->status, ['cancelled', 'not_manufactured', 'partially_completed'], true);
        $this->cancelled += (int) ($item->status === 'cancelled');
        $this->notManufactured += (int) ($item->status === 'not_manufactured');
        $this->partiallyCompleted += (int) ($item->status === 'partially_completed');
        $this->allocated++;
        $this->manufactured += (int) $manufactured;
        $this->verified += (int) ($item->status === 'verified');
        $this->totalProgress += $item->progress_percent;
        $this->awaitingDelivery += (int) (! $manufactured && ! $terminalUnfinished && $custody === 'awaiting_delivery');
        $this->awaitingCollection += (int) ($manufactured && $custody === 'with_worker');
        $this->awaitingReturn += (int) ($custody === 'with_driver');
        $this->awaitingVerification += (int) ($item->status === 'completed' && $qualifiedReceipt);
        $this->openDiscrepancies += $item->open_discrepancies;
        $this->affectedItems += (int) ($item->open_discrepancies > 0);
        $this->custodyIssues += (int) ($custody === 'needs_review' || ($manufactured && $custody === 'awaiting_delivery'));
    }

    /** @return array<string, int|float|null> */
    public function summary(): array
    {
        return [
            'planned' => $this->planned, 'unallocated' => $this->unallocated, 'inconsistentBatches' => $this->inconsistentBatches,
            'allocated' => $this->allocated, 'manufactured' => $this->manufactured, 'verified' => $this->verified,
            'remaining' => $this->allocated - $this->manufactured,
            'cancelled' => $this->cancelled, 'notManufactured' => $this->notManufactured, 'partiallyCompleted' => $this->partiallyCompleted,
            'completionRate' => $this->ratio($this->manufactured * 100, $this->allocated),
            'verificationRate' => $this->ratio($this->verified * 100, $this->manufactured),
            'averageProgress' => $this->ratio($this->totalProgress, $this->allocated),
            'awaitingDelivery' => $this->awaitingDelivery, 'awaitingCollection' => $this->awaitingCollection,
            'awaitingReturn' => $this->awaitingReturn, 'awaitingVerification' => $this->awaitingVerification,
            'openDiscrepancies' => $this->openDiscrepancies, 'affectedItems' => $this->affectedItems,
            'custodyIssues' => $this->custodyIssues,
        ];
    }

    private function ratio(int $numerator, int $denominator): ?float
    {
        return $denominator === 0 ? null : round($numerator / $denominator, 2);
    }
}
