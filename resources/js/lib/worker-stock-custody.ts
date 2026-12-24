export type WorkerStockCounts = {
    awaitingWorker: number;
    withWorker: number;
    notReceived: number;
    needsReview: number;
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
    if (card.notReceived > 0)
        return {
            current:
                card.withWorker > 0 ? 'Partial Receipt' : 'No NETs Received',
            next: 'Driver Handover',
            tone: 'warning',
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
