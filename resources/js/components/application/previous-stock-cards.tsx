import PendingStockReceipts, {
    type ReceiptOffer,
} from '@/components/application/pending-stock-receipts';
import CustodyReceiptHistory from '@/components/application/custody-receipt-history';
import type { CustodyReceipt } from '@/lib/custody-history';
import { deliveryDate } from '@/lib/driver-handovers';
import { collectionStatus } from '@/lib/collection-status';
import type { ReactNode } from 'react';

export type CollectionCard = {
    stock_id: string | null;
    worker_name: string;
    employee_code: string;
    type_name: string;
    week_start: string;
    held: number;
    collected: number;
    accounted: number;
    ready: boolean;
    pendingOffers: ReceiptOffer[];
    history: CustodyReceipt[];
    manufacturing: Record<string, number>;
};

export default function PreviousStockCards({
    cards,
    verify = true,
    renderAction,
}: {
    cards: CollectionCard[];
    verify?: boolean;
    renderAction?: (card: CollectionCard) => ReactNode;
}) {
    return (
        <section className="space-y-3" aria-label="Previous Stock Collection">
            {cards.length === 0 && (
                <p className="rounded-2xl border border-ash-200 bg-white p-5 text-sm text-ash-600">
                    No Previous Stock to Collect for this route.
                </p>
            )}
            {cards.map((card) => (
                <article
                    key={card.stock_id ?? card.employee_code}
                    className="space-y-3 rounded-2xl border border-ash-200 bg-white p-4 text-brand-blue"
                >
                    <header className="flex flex-wrap items-start justify-between gap-2">
                        <div>
                            <h2 className="font-semibold">
                                {card.worker_name}
                            </h2>
                            <p className="text-xs text-ash-600">
                                {card.employee_code} · {card.type_name}
                            </p>
                        </div>
                        <span className="rounded-lg bg-brand-blue-light px-2 py-1 text-xs font-medium">
                            {collectionStatus(card)}
                        </span>
                    </header>
                    <p className="text-xs text-ash-600">
                        Original stock week: {deliveryDate(card.week_start)}
                    </p>
                    <dl className="grid grid-cols-3 gap-2 rounded-xl bg-ash-50 p-3 text-center text-xs">
                        {(
                            [
                                ['With Worker', card.held],
                                ['Collected', card.collected],
                                ['Accounted For', card.accounted],
                            ] as const
                        ).map(([label, value]) => (
                            <div key={label}>
                                <dt>{label}</dt>
                                <dd className="mt-1 text-lg font-semibold">
                                    {value}
                                </dd>
                            </div>
                        ))}
                    </dl>
                    <p className="text-xs text-ash-600">
                        {Object.entries(card.manufacturing)
                            .filter(([, count]) => count > 0)
                            .map(
                                ([status, count]) =>
                                    `${status.replaceAll('_', ' ')}: ${count}`,
                            )
                            .join(' · ')}
                    </p>
                    {verify && (
                        <PendingStockReceipts
                            providedOffers={card.pendingOffers}
                            compact
                            compactButtonLabel="Verify Collection"
                        />
                    )}
                    {renderAction?.(card)}
                    <details className="rounded-lg border border-ash-200 p-3 text-sm">
                        <summary className="cursor-pointer font-medium">
                            Collection History
                        </summary>
                        <CustodyReceiptHistory receipts={card.history} />
                    </details>
                </article>
            ))}
        </section>
    );
}
