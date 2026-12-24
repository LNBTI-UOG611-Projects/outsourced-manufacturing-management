/** Unchecked or no-longer-eligible NETs never enter the existing offer payload. */
export function workerOfferLines(
    items: { item_id: string; eligible: boolean }[],
    selected: string[],
): { item_id: string; outcome: 'transferred' }[] {
    const ids = new Set(selected);
    const seen = new Set<string>();
    return items.flatMap((item) => {
        if (!item.eligible || !ids.has(item.item_id) || seen.has(item.item_id))
            return [];
        seen.add(item.item_id);
        // Existing endpoint interprets this as an offer, pending receiver verification.
        return [{ item_id: item.item_id, outcome: 'transferred' as const }];
    });
}
