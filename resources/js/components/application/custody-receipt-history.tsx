import { ChevronDown } from 'lucide-react';
import { receiptConfirmationTime } from '@/lib/driver-handovers';
import { receiptOutcome, type CustodyReceipt } from '@/lib/custody-history';
const roleName = (role: string) =>
    ({
        delivery_staff: 'Driver',
        outside_worker: 'Worker',
        supervisor: 'Supervisor',
        manager: 'Manager',
    })[role] ?? role.replaceAll('_', ' ');

export default function CustodyReceiptHistory({
    receipts,
}: {
    receipts: CustodyReceipt[];
}) {
    if (!receipts.length)
        return (
            <p className="py-6 text-center text-sm text-ash-600">
                No receiver-verified handover records yet.
            </p>
        );
    return (
        <ol className="space-y-3" aria-label="Custody receipt history">
            {receipts.map((receipt) => (
                <li
                    key={receipt.handover_id}
                    className="space-y-3 rounded-xl border border-ash-200 bg-white p-4 text-sm"
                >
                    <div className="flex flex-wrap items-start justify-between gap-2">
                        <h3 className="font-semibold">
                            {receipt.type === 'company_to_driver'
                                ? 'Company \u2192 Driver'
                                : receipt.type === 'worker_to_driver'
                                  ? 'Worker \u2192 Driver'
                                  : receipt.type === 'driver_to_company'
                                    ? 'Driver \u2192 Company'
                                    : 'Driver \u2192 Worker'}
                        </h3>
                        <span className="rounded-md bg-brand-blue-light px-2 py-1 text-xs font-medium">
                            {receiptOutcome(receipt)}
                        </span>
                    </div>
                    <div>
                        <p className="font-medium">
                            Offer created · {receipt.offered} NETs
                        </p>
                        <p className="text-xs text-ash-600">
                            {receipt.sender_name} (
                            {roleName(receipt.sender_role)}) {'\u2192'}{' '}
                            {receipt.receiver_name} (
                            {roleName(receipt.receiver_role)})
                        </p>
                        <p className="mt-1 text-xs text-ash-500">
                            {receipt.offered_at
                                ? receiptConfirmationTime(receipt.offered_at)
                                : 'Offer time unavailable'}
                        </p>
                    </div>
                    {receipt.confirmed_at && (
                        <div className="border-t border-ash-100 pt-3">
                            <p>
                                {receipt.received} received ·{' '}
                                {receipt.not_received} not received
                            </p>
                            <p className="mt-1 text-xs text-ash-600">
                                Verified by{' '}
                                {receipt.verified_by ?? receipt.receiver_name} (
                                {roleName(receipt.receiver_role)})
                            </p>
                            <p className="mt-1 text-xs text-ash-500">
                                {receiptConfirmationTime(receipt.confirmed_at)}
                            </p>
                        </div>
                    )}
                    {receipt.not_received_numbers.length > 0 && (
                        <div className="rounded-lg bg-brand-red-light p-3 text-brand-red">
                            <p className="text-xs font-semibold">
                                Not received · {receipt.not_received}
                            </p>
                            <p className="mt-1 font-mono text-xs break-words">
                                {receipt.not_received_numbers.join(', ')}
                            </p>
                            <p className="mt-1 text-xs">
                                Custody stayed with{' '}
                                {receipt.type === 'company_to_driver'
                                    ? 'Company'
                                    : 'Driver'}{' '}
                                at confirmation.
                            </p>
                        </div>
                    )}
                    <details className="group border-t border-ash-100 pt-2">
                        <summary className="flex cursor-pointer list-none items-center justify-between gap-2 text-xs font-medium">
                            NET numbers
                            <ChevronDown className="size-4 transition-transform group-open:rotate-180" />
                        </summary>
                        <div className="mt-3 space-y-2 font-mono text-xs break-words">
                            <p>
                                <span className="font-sans font-medium">
                                    Offered:{' '}
                                </span>
                                {receipt.offered_numbers.join(', ') || 'None'}
                            </p>
                            {receipt.confirmed_at && (
                                <p>
                                    <span className="font-sans font-medium">
                                        Received:{' '}
                                    </span>
                                    {receipt.received_numbers.join(', ') ||
                                        'None'}
                                </p>
                            )}
                        </div>
                    </details>
                </li>
            ))}
        </ol>
    );
}
