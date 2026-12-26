export type WorkerStockCounts = {
    awaitingWorker: number;
    withWorker: number;
    notReceived: number;
    needsReview: number;
    received?: number;
    pendingDriver?: number;
    collected?: number;
    withDriver?: number;
    atCompany?: number;
    isPreviousWeek?: boolean;
    manufacturing?: { completed: number; verified: number };
    collection?: { ready: boolean; eligible: unknown[] } | null;
};

export function workerStockState(card: WorkerStockCounts) {
    if (card.needsReview > 0)
        return {
            current: 'Custody Needs Review',
            next: 'Review Receipt',
            tone: 'warning',
        };
    if (card.awaitingWorker > 0)
        return {
            current: 'Pending Verification',
            next: 'Verify Receipt',
            tone: 'pending',
        };
    if ((card.pendingDriver ?? 0) > 0)
        return {
            current: 'Pending Driver Verification',
            next: 'Await Driver Confirmation',
            tone: 'pending',
        };
    if ((card.collected ?? 0) > 0 && card.withWorker > 0)
        return {
            current: 'Partially Collected',
            next: card.collection?.ready
                ? 'Collection Finalized'
                : card.collection?.eligible.length
                  ? 'Prepare Collection'
                  : 'Await Driver Arrival',
            tone: 'warning',
        };
    if (
        (card.atCompany ?? 0) > 0 &&
        card.withWorker === 0 &&
        (card.withDriver ?? 0) === 0
    )
        return {
            current: 'With Company',
            next: 'Company Inspection',
            tone: 'received',
        };
    if ((card.withDriver ?? 0) > 0 && card.withWorker === 0)
        return {
            current: 'Collected by Driver',
            next: 'Company Return',
            tone: 'received',
        };
    if (card.notReceived > 0)
        return {
            current:
                card.withWorker > 0 ? 'Partial Receipt' : 'No NETs Received',
            next: 'Driver Handover',
            tone: 'warning',
        };
    if (
        card.withWorker > 0 &&
        (card.isPreviousWeek ||
            card.manufacturing?.completed === card.withWorker)
    )
        return {
            current: 'Awaiting Driver Collection',
            next: card.collection?.ready
                ? 'Collection Finalized'
                : card.collection?.eligible.length
                  ? 'Prepare Collection'
                  : 'Await Driver Arrival',
            tone: 'received',
        };
    if (card.withWorker > 0)
        return {
            current: 'With Worker',
            next: 'Manufacturing',
            tone: 'received',
        };
    return {
        current: 'Awaiting Delivery',
        next: 'Driver Handover',
        tone: 'pending',
    };
}
