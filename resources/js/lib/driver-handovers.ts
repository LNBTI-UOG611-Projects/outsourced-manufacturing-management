export type HandoverCounts = {
    total: number;
    received: number;
    missing: number;
    delivered: number;
    awaitingWorker: number;
    pendingOffers: unknown[];
};

export function driverHandoverStatus(
    card: HandoverCounts,
    direction: 'receive' | 'deliver',
): string {
    if (direction === 'deliver' && card.awaitingWorker > 0)
        return 'Pending Verification';
    if (direction === 'receive' && card.pendingOffers.length > 0)
        return card.received > 0
            ? 'Partially Received'
            : 'Pending Verification';
    if (card.total > 0 && card.delivered === card.total) return 'Delivered';
    if (card.received === 0) return 'Not Received';
    return card.missing > 0 ? 'Partially Received' : 'Received';
}

export function deliveryDate(value: string): string {
    return new Intl.DateTimeFormat('en-GB', {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
        timeZone: 'Asia/Colombo',
    }).format(new Date(`${value}T12:00:00+05:30`));
}

// Backend delivery periods use an exclusive end; display the last included day.
export function inclusiveDeliveryWeek<T extends { start: string; end: string }>(
    period: T,
): T {
    const end = new Date(period.end + 'T12:00:00Z');
    end.setUTCDate(end.getUTCDate() - 1);
    return { ...period, end: end.toISOString().slice(0, 10) };
}

export function deliveryWeekRange(period: {
    start: string;
    end: string;
}): string {
    const inclusive = inclusiveDeliveryWeek(period);
    return deliveryDate(inclusive.start) + ' - ' + deliveryDate(inclusive.end);
}

export type DeliveryProgress = HandoverCounts & {
    withDriver: number;
    companyNotReceived: number;
    workerNotReceived: number;
    needsReview: number;
    stopDeliveryReady: boolean;
};

export function workerDeliveryProgress(card: DeliveryProgress) {
    const companyFinalized =
        card.total > 0 &&
        card.received + card.companyNotReceived === card.total &&
        card.pendingOffers.length === 0;
    const complete =
        companyFinalized &&
        card.needsReview === 0 &&
        card.withDriver === 0 &&
        card.awaitingWorker === 0 &&
        card.delivered === card.received;
    if (card.needsReview > 0)
        return {
            current: 'Custody Needs Review',
            next: 'Review Custody',
            tone: 'warning',
            complete: false,
        };
    if (card.pendingOffers.length > 0)
        return {
            current: 'Awaiting Company Receipt',
            next: 'Verify Company Receipt',
            tone: 'pending',
            complete: false,
        };
    if (card.awaitingWorker > 0)
        return {
            current: 'Pending Worker Verification',
            next: 'Await Worker Verification',
            tone: 'pending',
            complete: false,
        };
    if (complete)
        return {
            current:
                card.received > 0
                    ? 'Delivered to Worker'
                    : 'No NETs to Deliver',
            next: card.stopDeliveryReady
                ? 'Complete Stop'
                : 'Complete Delivery',
            tone: 'complete',
            complete: true,
        };
    if (card.withDriver > 0 && card.workerNotReceived > 0)
        return {
            current: 'Partial Worker Receipt',
            next: 'Resolve Remaining NETs',
            tone: 'warning',
            complete: false,
        };
    if (card.withDriver > 0)
        return {
            current: 'With Driver',
            next: 'Deliver to Worker',
            tone: 'pending',
            complete: false,
        };
    return {
        current: 'Awaiting Company Receipt',
        next: 'Verify Company Receipt',
        tone: 'pending',
        complete: false,
    };
}

export function receiptConfirmationTime(value: string | null): string {
    return value
        ? new Intl.DateTimeFormat('en-GB', {
              dateStyle: 'medium',
              timeStyle: 'medium',
              timeZone: 'Asia/Colombo',
          }).format(new Date(value)) + ' / Asia/Colombo'
        : 'Confirmation time unavailable';
}
