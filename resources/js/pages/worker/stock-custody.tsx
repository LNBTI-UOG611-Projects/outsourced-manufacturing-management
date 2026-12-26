import { Head, Link, router } from '@inertiajs/react';
import { CalendarDays, PackageCheck } from 'lucide-react';
import SearchOptions from '@/components/accounts/search-options';
import PendingStockReceipts, {
    type ReceiptOffer,
} from '@/components/application/pending-stock-receipts';
import { Button } from '@/components/ui/button';
import PreviousStockOffer, {
    type CollectionOfferContext,
} from '@/components/application/previous-stock-offer';
import {
    deliveryDate,
    deliveryWeekRange,
    receiptConfirmationTime,
} from '@/lib/driver-handovers';
import {
    workerStockState,
    type WorkerStockCounts,
} from '@/lib/worker-stock-custody';
import { cn } from '@/lib/utils';

type Period = { start: string; end: string };
type Filters = {
    week: 'previous' | 'current' | 'upcoming' | 'all';
    week_start: string;
};
type History = {
    handover_id: string;
    status: string;
    driver_name: string;
    offered_at: string;
    receiver_confirmed_at: string;
    received: string[];
    not_received: string[];
};
type Card = WorkerStockCounts & {
    stock_id: string;
    type_name: string;
    delivery_week: string;
    schedule_date: string;
    planned_quantity: number;
    offered: number;
    pendingOffers: ReceiptOffer[];
    receiptHistory: History[];
    received: number;
    collectionAvailable: boolean;
    collection: CollectionOfferContext | null;
    manufacturing: Record<
        | 'not_started'
        | 'in_progress'
        | 'completed'
        | 'verified'
        | 'partially_completed'
        | 'not_manufactured'
        | 'cancelled'
        | 'problem_reported',
        number
    >;
    openDiscrepancies: {
        unique_net_no: string;
        category: string;
        description: string;
        reported_at: string;
        status: string;
    }[];
    collectionHistory: {
        handover_id: string;
        status: string;
        driver_name: string;
        route_name: string;
        schedule_date: string;
        offered_at: string;
        receiver_confirmed_at: string | null;
        received: string[];
        not_received: string[];
        pending: string[];
        unverified: string[];
    }[];
};
const manufacturingLabels: Record<keyof Card['manufacturing'], string> = {
    not_started: 'Not Started',
    in_progress: 'In Progress',
    completed: 'Completed',
    verified: 'Verified',
    partially_completed: 'Partially Completed',
    not_manufactured: 'Not Manufactured',
    cancelled: 'Cancelled',
    problem_reported: 'Problem Reported',
};
export default function StockCustody({
    filters,
    periods,
    previousWeeks,
    stocks,
}: {
    filters: Filters;
    periods: { current: Period; upcoming: Period };
    previousWeeks: Period[];
    stocks: {
        data: Card[];
        current_page: number;
        last_page: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
}) {
    function apply(changes: Partial<Filters>) {
        router.get(
            '/worker/stock-custody',
            { ...filters, ...changes },
            { preserveScroll: true, preserveState: true },
        );
    }
    return (
        <div className="space-y-4 text-brand-blue">
            <Head title="Stock Custody" />
            <header>
                <h1 className="text-2xl font-semibold tracking-tight">
                    Stock Custody
                </h1>
            </header>
            <section
                aria-label="Stock filters"
                className="space-y-4 rounded-2xl border border-ash-200 bg-white p-4"
            >
                <fieldset className="space-y-2">
                    <legend className="mb-1.5 text-sm font-medium">
                        Delivery week
                    </legend>
                    <div className="grid grid-cols-2 gap-2 md:grid-cols-4">
                        {(
                            [
                                ['previous', 'Previous Weeks'],
                                ['current', 'Current Week'],
                                ['upcoming', 'Upcoming Week'],
                                ['all', 'All Weeks'],
                            ] as const
                        ).map(([value, label]) => {
                            const previous =
                                previousWeeks.find(
                                    (week) => week.start === filters.week_start,
                                ) ?? previousWeeks[0];
                            const range =
                                value === 'all'
                                    ? 'Every week'
                                    : value === 'previous'
                                      ? previous
                                          ? deliveryWeekRange(previous)
                                          : 'No previous weeks'
                                      : deliveryWeekRange(periods[value]);
                            return (
                                <Button
                                    key={value}
                                    type="button"
                                    variant="outline"
                                    aria-pressed={filters.week === value}
                                    onClick={() =>
                                        apply({ week: value, week_start: '' })
                                    }
                                    className={cn(
                                        'h-auto min-h-16 min-w-0 flex-col gap-1 px-2 py-3 whitespace-normal',
                                        filters.week === value
                                            ? 'border-brand-blue bg-brand-blue text-white hover:bg-brand-blue-hover hover:text-white dark:hover:bg-brand-blue-hover'
                                            : 'border-ash-200 bg-white text-brand-blue hover:bg-brand-blue-light hover:text-brand-blue',
                                    )}
                                >
                                    <span>{label}</span>
                                    <span className="text-[11px] font-normal opacity-80">
                                        {range}
                                    </span>
                                </Button>
                            );
                        })}
                    </div>
                    {filters.week === 'previous' && (
                        <div className="space-y-1.5">
                            <label
                                htmlFor="worker-previous-week"
                                className="text-sm font-medium"
                            >
                                Previous delivery week
                            </label>
                            <SearchOptions
                                id="worker-previous-week"
                                floating
                                value={filters.week_start}
                                placeholder="No previous weeks"
                                options={previousWeeks.map((week) => ({
                                    value: week.start,
                                    label: deliveryWeekRange(week),
                                }))}
                                onChange={(value) =>
                                    apply({ week_start: value })
                                }
                            />
                            {previousWeeks.length === 0 && (
                                <p className="text-xs text-ash-600">
                                    No previous weeks
                                </p>
                            )}
                        </div>
                    )}
                </fieldset>
            </section>
            <section aria-label="Worker stocks" className="space-y-3">
                {stocks.data.length === 0 && (
                    <div className="space-y-2 rounded-2xl border border-ash-200 bg-white p-6 text-center">
                        <PackageCheck className="mx-auto size-8 text-ash-400" />
                        <h2 className="font-semibold">
                            No stocks for this delivery week
                        </h2>
                        <p className="text-sm text-ash-600">
                            Try another week or All Weeks.
                        </p>
                    </div>
                )}
                {stocks.data.map((card) => {
                    const state = workerStockState(card);
                    const end = new Date(card.delivery_week + 'T12:00:00Z');
                    end.setUTCDate(end.getUTCDate() + 7);
                    return (
                        <article
                            key={card.stock_id}
                            data-stock-week={card.delivery_week}
                            className="space-y-3 rounded-2xl border border-ash-200 bg-white p-4 sm:p-5"
                        >
                            <header className="flex flex-wrap items-start justify-between gap-3">
                                <h2 className="min-w-0 flex-1 text-base font-semibold break-words">
                                    {card.type_name}
                                </h2>
                                <div className="flex max-w-full flex-wrap gap-2 sm:max-w-[55%] sm:justify-end">
                                    <span
                                        className={cn(
                                            'rounded-xl px-2.5 py-1.5 text-xs',
                                            state.tone === 'received'
                                                ? 'bg-green-50 text-green-700'
                                                : state.tone === 'warning'
                                                  ? 'bg-brand-red-light text-brand-red'
                                                  : 'bg-brand-blue-light text-brand-blue',
                                        )}
                                    >
                                        <span className="block text-[10px] font-medium opacity-75">
                                            Current State
                                        </span>
                                        <span className="font-semibold">
                                            {state.current}
                                        </span>
                                    </span>
                                    <span className="rounded-xl border border-ash-200 bg-ash-50 px-2.5 py-1.5 text-xs">
                                        <span className="block text-[10px] font-medium text-ash-600">
                                            Next Step
                                        </span>
                                        <span className="font-semibold">
                                            {state.next}
                                        </span>
                                    </span>
                                </div>
                            </header>
                            <div className="space-y-1 text-sm text-ash-600">
                                <p>
                                    Original stock week:{' '}
                                    {deliveryWeekRange({
                                        start: card.delivery_week,
                                        end: end.toISOString().slice(0, 10),
                                    })}
                                </p>
                                <p className="flex items-center gap-1.5">
                                    <CalendarDays
                                        className="size-3.5 shrink-0"
                                        aria-hidden="true"
                                    />
                                    Scheduled:{' '}
                                    {deliveryDate(card.schedule_date)}
                                </p>
                            </div>
                            <dl className="grid grid-cols-2 gap-3 rounded-xl bg-ash-50 p-3 text-center sm:grid-cols-4">
                                {[
                                    ['Planned', card.planned_quantity],
                                    ['Worker Received', card.received],
                                    ['Still With You', card.withWorker],
                                    [
                                        'Awaiting Confirmation',
                                        card.awaitingWorker,
                                    ],
                                    ...(card.notReceived > 0
                                        ? [['Not Received', card.notReceived]]
                                        : []),
                                ].map(([label, count]) => (
                                    <div key={label}>
                                        <dt className="text-[11px] text-ash-600">
                                            {label}
                                        </dt>
                                        <dd className="mt-1 text-lg font-semibold">
                                            {count}
                                        </dd>
                                    </div>
                                ))}
                            </dl>
                            <section
                                aria-label="Manufacturing summary"
                                className="space-y-2 border-t border-ash-100 pt-3"
                            >
                                <h3 className="text-sm font-medium">
                                    Manufacturing
                                </h3>
                                <dl className="flex flex-wrap gap-2">
                                    {Object.entries(card.manufacturing)
                                        .filter(([, count]) => count > 0)
                                        .map(([status, count]) => (
                                            <div
                                                key={status}
                                                className="rounded-lg bg-ash-50 px-2.5 py-1.5 text-xs"
                                            >
                                                <dt className="inline text-ash-600">
                                                    {
                                                        manufacturingLabels[
                                                            status as keyof Card['manufacturing']
                                                        ]
                                                    }
                                                    :{' '}
                                                </dt>
                                                <dd className="inline font-semibold">
                                                    {count}
                                                </dd>
                                            </div>
                                        ))}
                                </dl>
                                {card.received === 0 && (
                                    <p className="text-xs text-ash-600">
                                        No independently received NETs yet.
                                    </p>
                                )}
                                {card.openDiscrepancies.length > 0 && (
                                    <details className="rounded-lg bg-brand-red-light p-3 text-xs text-brand-red">
                                        <summary className="cursor-pointer font-medium">
                                            Open inspection reports (
                                            {card.openDiscrepancies.length})
                                        </summary>
                                        {card.openDiscrepancies.map(
                                            (issue, index) => (
                                                <div
                                                    key={`${issue.unique_net_no}-${index}`}
                                                    className="mt-2 space-y-1"
                                                >
                                                    <p className="font-mono font-semibold">
                                                        {issue.unique_net_no}
                                                    </p>
                                                    <p className="break-words">
                                                        {issue.description}
                                                    </p>
                                                    <p>
                                                        {receiptConfirmationTime(
                                                            issue.reported_at,
                                                        )}{' '}
                                                        ·{' '}
                                                        {issue.status === 'open'
                                                            ? 'Open'
                                                            : issue.status}
                                                    </p>
                                                </div>
                                            ),
                                        )}
                                    </details>
                                )}
                            </section>
                            <PendingStockReceipts
                                providedOffers={card.pendingOffers}
                                compact
                                compactButtonLabel="Verify New NET Receipt"
                            />
                            {card.collection && (
                                <PreviousStockOffer context={card.collection} />
                            )}
                            <details className="rounded-lg border border-ash-200 p-3 text-sm">
                                <summary className="cursor-pointer font-medium">
                                    Receipt History
                                </summary>
                                {card.receiptHistory.length === 0 && (
                                    <p className="mt-2 text-ash-600">
                                        No finalized Worker receipt yet.
                                    </p>
                                )}
                                {card.receiptHistory.map((receipt) => (
                                    <div
                                        key={receipt.handover_id}
                                        className="mt-3 space-y-2 border-t border-ash-100 pt-3"
                                    >
                                        <p className="font-semibold">
                                            {receipt.status === 'completed'
                                                ? 'Full Receipt'
                                                : receipt.status === 'partial'
                                                  ? 'Partial Receipt'
                                                  : 'No NETs Received'}{' '}
                                            &mdash; {receipt.received.length}{' '}
                                            received,{' '}
                                            {receipt.not_received.length} not
                                            received
                                        </p>
                                        <p className="break-words">
                                            Driver: {receipt.driver_name}
                                        </p>
                                        <p className="text-xs text-ash-600">
                                            Handover offered:{' '}
                                            {receiptConfirmationTime(
                                                receipt.offered_at,
                                            )}
                                        </p>
                                        <p className="text-xs text-ash-600">
                                            Worker confirmed:{' '}
                                            {receiptConfirmationTime(
                                                receipt.receiver_confirmed_at,
                                            )}
                                        </p>
                                        <details>
                                            <summary className="cursor-pointer font-medium">
                                                View NET numbers
                                            </summary>
                                            <p className="mt-2 break-words">
                                                Verified:{' '}
                                                <span className="font-mono">
                                                    {receipt.received.join(
                                                        ', ',
                                                    ) || 'None'}
                                                </span>
                                            </p>
                                            <p className="mt-2 break-words">
                                                Not received:{' '}
                                                <span className="font-mono">
                                                    {receipt.not_received.join(
                                                        ', ',
                                                    ) || 'None'}
                                                </span>
                                            </p>
                                        </details>
                                    </div>
                                ))}
                            </details>
                            {card.collectionHistory.length > 0 && (
                                <details className="rounded-lg border border-ash-200 p-3 text-sm">
                                    <summary className="cursor-pointer font-medium">
                                        Outgoing Collection History
                                    </summary>
                                    {card.collectionHistory.map(
                                        (collection) => (
                                            <div
                                                key={collection.handover_id}
                                                className="mt-3 space-y-2 border-t border-ash-100 pt-3"
                                            >
                                                <p className="font-semibold">
                                                    {collection.status ===
                                                    'pending'
                                                        ? 'Pending Driver Verification'
                                                        : collection.unverified
                                                                .length > 0
                                                          ? 'Collection Evidence Requires Review'
                                                          : collection
                                                                  .not_received
                                                                  .length > 0
                                                            ? 'Partially Collected'
                                                            : collection
                                                                    .received
                                                                    .length > 0
                                                              ? 'Collected by Driver'
                                                              : 'No NETs Collected'}
                                                </p>
                                                <p>
                                                    Driver:{' '}
                                                    {collection.driver_name}
                                                </p>
                                                <p className="text-xs text-ash-600">
                                                    {collection.route_name} ·{' '}
                                                    {deliveryDate(
                                                        collection.schedule_date,
                                                    )}
                                                </p>
                                                <p className="text-xs text-ash-600">
                                                    Offered:{' '}
                                                    {receiptConfirmationTime(
                                                        collection.offered_at,
                                                    )}
                                                </p>
                                                {collection.receiver_confirmed_at && (
                                                    <p className="text-xs text-ash-600">
                                                        Driver confirmed:{' '}
                                                        {receiptConfirmationTime(
                                                            collection.receiver_confirmed_at,
                                                        )}
                                                    </p>
                                                )}
                                                <p className="text-xs">
                                                    {collection.received.length}{' '}
                                                    Driver-confirmed ·{' '}
                                                    {
                                                        collection.not_received
                                                            .length
                                                    }{' '}
                                                    not received ·{' '}
                                                    {collection.pending.length}{' '}
                                                    pending
                                                </p>
                                                <details className="text-xs">
                                                    <summary className="cursor-pointer font-medium">
                                                        View NET numbers
                                                    </summary>
                                                    {[
                                                        [
                                                            'Driver-confirmed',
                                                            collection.received,
                                                        ],
                                                        [
                                                            'Not received',
                                                            collection.not_received,
                                                        ],
                                                        [
                                                            'Pending verification',
                                                            collection.pending,
                                                        ],
                                                        [
                                                            'Requires review',
                                                            collection.unverified,
                                                        ],
                                                    ].map(
                                                        ([label, numbers]) => (
                                                            <p
                                                                key={String(
                                                                    label,
                                                                )}
                                                                className="mt-2 break-words"
                                                            >
                                                                {String(label)}:{' '}
                                                                <span className="font-mono">
                                                                    {(
                                                                        numbers as string[]
                                                                    ).join(
                                                                        ', ',
                                                                    ) || 'None'}
                                                                </span>
                                                            </p>
                                                        ),
                                                    )}
                                                </details>
                                            </div>
                                        ),
                                    )}
                                </details>
                            )}
                            {!card.collectionAvailable &&
                                (card.pendingDriver ?? 0) === 0 &&
                                card.withWorker > 0 &&
                                (card.isPreviousWeek ||
                                    card.manufacturing.completed > 0) && (
                                    <div className="rounded-lg bg-brand-blue-light p-3 text-sm">
                                        <span className="font-medium">
                                            Awaiting Driver arrival
                                        </span>
                                        <p className="mt-1 text-xs text-ash-600">
                                            Collection opens after the Driver
                                            arrives at your stop. NETs remain
                                            with you until the Driver
                                            independently confirms collection.
                                        </p>
                                    </div>
                                )}
                        </article>
                    );
                })}
                {stocks.last_page > 1 && (
                    <nav
                        aria-label="Stock pages"
                        className="flex items-center justify-between gap-3"
                    >
                        {stocks.prev_page_url ? (
                            <Button asChild variant="outline">
                                <Link href={stocks.prev_page_url}>
                                    Previous
                                </Link>
                            </Button>
                        ) : (
                            <span />
                        )}
                        <span className="text-sm">
                            {stocks.current_page} / {stocks.last_page}
                        </span>
                        {stocks.next_page_url && (
                            <Button asChild variant="outline">
                                <Link href={stocks.next_page_url}>Next</Link>
                            </Button>
                        )}
                    </nav>
                )}
            </section>
        </div>
    );
}
