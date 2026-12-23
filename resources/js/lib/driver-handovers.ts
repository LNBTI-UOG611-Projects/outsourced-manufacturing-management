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
