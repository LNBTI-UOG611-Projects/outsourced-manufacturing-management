export function collectionStatus(card: {
    stock_id: string | null;
    pendingOffers: unknown[];
    ready: boolean;
    held: number;
    collected: number;
}): string {
    if (card.stock_id === null) return 'No Collection Required';
    if (card.pendingOffers.length > 0) return 'Awaiting Driver Verification';
    if (!card.ready) return 'Awaiting Collection';
    if (card.held > 0)
        return card.collected > 0 ? 'Partial Collection' : 'No NETs Collected';
    return 'Collection Finalized';
}
