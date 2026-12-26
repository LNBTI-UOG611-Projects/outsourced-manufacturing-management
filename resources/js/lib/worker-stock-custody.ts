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
            next: 'Collection Coming Soon',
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
            next: 'Collection Coming Soon',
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
