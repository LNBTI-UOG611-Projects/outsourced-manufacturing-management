export type CustodyCounts = {
    company: number;
    driver: number;
    worker: number;
    pending: number;
    review: number;
};
export type CustodyReceipt = {
    handover_id: string;
    assignment_id: string;
    type:
        | 'company_to_driver'
        | 'driver_to_worker'
        | 'worker_to_driver'
        | 'driver_to_company';
    status: string;
    offered_at: string | null;
    confirmed_at: string | null;
    verified_by: string | null;
    sender_name: string;
    sender_role: string;
    receiver_name: string;
    receiver_role: string;
    offered: number;
    received: number;
    not_received: number;
    offered_numbers: string[];
    received_numbers: string[];
    not_received_numbers: string[];
};

export function custodyStateLabel(
    counts: CustodyCounts,
    status: string,
): string {
    if (counts.review > 0 || status === 'Needs Review') return 'Needs Review';
    if (counts.pending > 0) return 'Pending Verification';
    const total = counts.company + counts.driver + counts.worker;
    if (!total) return 'No NETs';
    if (counts.worker > 0 && counts.worker < total) return 'Partial / Worker';
    if (counts.driver > 0 && counts.driver < total) return 'Partial / Driver';
    if (status.includes('Mixed Custody')) return 'Mixed Custody';
    if (counts.worker === total) return 'With Worker';
    if (counts.driver === total) return 'With Driver';
    return 'With Company';
}

export function receiptOutcome(receipt: CustodyReceipt): string {
    if (receipt.status === 'pending') return 'Pending Verification';
    if (
        !receipt.confirmed_at ||
        receipt.received + receipt.not_received !== receipt.offered ||
        !receipt.offered
    )
        return 'Needs Review';
    if (receipt.received === 0) return 'No NETs Received';
    return receipt.not_received ? 'Partial Receipt' : 'Full Receipt';
}

export function receiptStageLabel(
    receipts: CustodyReceipt[],
    type: CustodyReceipt['type'],
): string {
    const relevant = receipts.filter((r) => r.type === type);
    if (!relevant.length) return 'Not offered';
    if (relevant.some((r) => r.status === 'pending'))
        return 'Pending Verification';
    return relevant.map(receiptOutcome).includes('Needs Review')
        ? 'Needs Review'
        : relevant.some((r) => r.not_received > 0)
          ? 'Finalized · Partial Receipt'
          : 'Finalized · Full Receipt';
}
