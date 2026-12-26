import { takeWorkerHandover } from '@/lib/worker-handover-intent';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import {
    ArrowRight,
    ArrowLeft,
    ArrowUpFromLine,
    CalendarDays,
    PackageCheck,
} from 'lucide-react';
import { useEffect, useRef, useState, type FormEvent } from 'react';
import PendingStockReceipts, {
    type ReceiptOffer,
} from '@/components/application/pending-stock-receipts';
import type { Net } from '@/components/manufacturing/distribution-workspace';
import WorkerNetOffer from '@/components/application/worker-net-offer';
import CompanyReturnPanel, {
    type CompanyReturnData,
} from '@/components/application/company-return-panel';
import PreviousStockCards, {
    type CollectionCard,
} from '@/components/application/previous-stock-cards';
import { Button } from '@/components/ui/button';
import SearchOptions from '@/components/accounts/search-options';
import { Label } from '@/components/ui/label';
import { useDriverRouteSelection } from '@/hooks/use-driver-route-selection';
import { cn } from '@/lib/utils';
import {
    deliveryDate,
    deliveryWeekRange,
    workerDeliveryProgress,
    receiptConfirmationTime,
} from '@/lib/driver-handovers';
import { index } from '@/routes/driver/stock-route';

type Filters = {
    week: string;
    week_start: string;
    direction: 'receive' | 'deliver';
    search: string;
    assignment: string;
    stock: string;
};
type Card = {
    stock_id: string;
    assignment_id: string;
    worker_name: string;
    employee_code: string;
    route_name: string;
    schedule_date: string;
    type_name: string;
    total: number;
    received: number;
    missing: number;
    withDriver: number;
    delivered: number;
    awaitingWorker: number;
    companyNotReceived: number;
    workerNotReceived: number;
    needsReview: number;
    stopDeliveryReady: boolean;
    pendingOffers: ReceiptOffer[];
    receiptHistory: {
        handover_id: string;
        status: string;
        offered: number;
        confirmed_at: string | null;
        received: string[];
        not_received: string[];
    }[];
    deliveryItems: Net[];
    visit_id: string | null;
    journey_status: string;
    canArrive: boolean;
    canDepart: boolean;
    stop: {
        stop_id: string;
        visit_id: string | null;
        worker_name: string;
        stop_sequence: number;
        status: 'pending' | 'arrived' | 'completed' | 'skipped';
    };
};
type Period = { start: string; end: string };
type ApprovedRoute = {
    assign_id: string;
    route_name: string;
    schedule_date: string;
    vehicle_number: string | null;
    delivery_day: number;
};
type Props = {
    companyReturn: CompanyReturnData | null;
    returnArrivalAllowed: boolean;
    simulationAllowed: boolean;
    collectionStocks: CollectionCard[];
    filters: Filters;
    previousWeeks: Period[];
    periods: Record<string, { current: Period; upcoming: Period }>;
    routes: ApprovedRoute[];
    today: string;
    routeReady: boolean;
    workerOptions: {
        value: string;
        label: string;
        stock: string;
        search: string;
    }[];
    stocks: {
        data: Card[];
        current_page: number;
        last_page: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
};

export default function DriverHandovers({
    filters,
    previousWeeks,
    periods,
    routes,
    stocks,
    today,
    workerOptions,
    collectionStocks,
    companyReturn,
    returnArrivalAllowed,
    simulationAllowed,
}: Props) {
    useDriverRouteSelection(filters);
    const form = useForm(filters);
    const completion = useForm({ confirmed: true });
    const completionPending = useRef(false);
    function completeStop(card: Card) {
        if (!card.stopDeliveryReady || completionPending.current) return;
        completionPending.current = true;
        completion.clearErrors();
        completion.post(
            '/driver/routes/' +
                card.assignment_id +
                '/stops/' +
                card.stop.stop_id +
                '/complete?' +
                new URLSearchParams({
                    week: filters.week,
                    week_start: filters.week_start,
                }),
            {
                preserveScroll: false,
                onFinish: () => {
                    completionPending.current = false;
                },
            },
        );
    }
    const [section, setSection] = useState<'delivery' | 'collection'>(
        'delivery',
    );
    // The receipt view already includes both stages of the outward journey.
    useEffect(() => {
        if (filters.direction === 'deliver') {
            router.get(
                index.url(),
                { ...filters, direction: 'receive' },
                {
                    replace: true,
                    preserveScroll: true,
                },
            );
        }
    }, [filters]);
    const [offering, setOffering] = useState<Card | null>(null);
    const driver = usePage<{ auth: { user: { user_id: string } } }>().props.auth
        .user.user_id;
    useEffect(() => {
        let storage: Storage;
        try {
            storage = sessionStorage;
        } catch {
            return;
        }
        const intent = takeWorkerHandover(
            storage,
            driver,
            filters.assignment,
            filters.stock,
        );
        if (!intent) return;
        const card = stocks.data.find(
            (candidate) =>
                candidate.assignment_id === intent.assignment &&
                candidate.stock_id === intent.stock &&
                candidate.stop.stop_id === intent.stop &&
                candidate.stop.status === 'arrived' &&
                candidate.journey_status === 'in_progress' &&
                candidate.visit_id !== null &&
                candidate.deliveryItems.some((item) => item.eligible),
        );
        if (card) setOffering(card);
    }, [driver, filters.assignment, filters.stock, stocks.data]);
    const navigation = {
        week: filters.week,
        week_start: filters.week_start,
        direction: 'receive',
        search: filters.search,
        stock: filters.stock,
        assignment: filters.assignment,
        workspace: 'handovers',
    };
    function apply(changes: Partial<Filters> = {}) {
        setOffering(null);
        router.get(
            index.url(),
            { ...form.data, ...changes, direction: 'receive' },
            {
                preserveScroll: true,
                preserveState: true,
                onSuccess: (page) =>
                    form.setData(page.props.filters as Filters),
            },
        );
    }
    function search(event: FormEvent) {
        event.preventDefault();
        apply();
    }
    return (
        <div
            className={cn(
                'space-y-4',
                filters.assignment && section === 'delivery' && 'pb-28',
            )}
        >
            <Head title="Handovers" />
            <header className="space-y-1">
                <h1 className="text-2xl font-semibold tracking-tight text-brand-blue">
                    Handovers
                </h1>
                <p className="text-sm text-ash-600">
                    Check NETs received from Company, then offer them to the
                    Worker. Every transfer requires receiver confirmation.
                </p>
                <p className="text-xs text-ash-500">
                    Sri Lanka business date: {deliveryDate(today)}
                </p>
            </header>
            <form
                onSubmit={search}
                className="space-y-3 rounded-2xl border border-ash-200 bg-white p-4"
            >
                <fieldset className="space-y-2">
                    <legend className="mb-1.5 text-sm font-medium text-brand-blue">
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
                            const selectedRoute = routes.find(
                                (route) =>
                                    route.assign_id === filters.assignment,
                            );
                            const zonePeriods = selectedRoute
                                ? [periods[String(selectedRoute.delivery_day)]]
                                : Object.values(periods);
                            const previous =
                                previousWeeks.find(
                                    (week) => week.start === filters.week_start,
                                ) ?? previousWeeks[0];
                            const ranges =
                                value === 'previous'
                                    ? previous
                                        ? [deliveryWeekRange(previous)]
                                        : []
                                    : value === 'all'
                                      ? []
                                      : [
                                            ...new Set(
                                                zonePeriods
                                                    .filter(Boolean)
                                                    .map((period) =>
                                                        deliveryWeekRange(
                                                            period[value],
                                                        ),
                                                    ),
                                            ),
                                        ];
                            return (
                                <Button
                                    key={value}
                                    type="button"
                                    variant="outline"
                                    aria-pressed={filters.week === value}
                                    onClick={() =>
                                        apply({
                                            week: value,
                                            week_start: '',
                                            stock: '',
                                        })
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
                                        {ranges.length
                                            ? ranges.join(' / ')
                                            : value === 'all'
                                              ? 'Every week'
                                              : value === 'previous'
                                                ? 'No previous weeks'
                                                : 'No approved routes'}
                                    </span>
                                </Button>
                            );
                        })}
                    </div>
                    {filters.week === 'previous' && (
                        <div className="space-y-1.5">
                            <Label
                                htmlFor="handover-history-week"
                                className="text-sm text-brand-blue"
                            >
                                Previous delivery week
                            </Label>
                            <select
                                id="handover-history-week"
                                value={form.data.week_start}
                                disabled={previousWeeks.length === 0}
                                onChange={(event) =>
                                    apply({
                                        week_start: event.target.value,
                                        stock: '',
                                    })
                                }
                                className="min-h-11 w-full rounded-lg border border-ash-200 bg-white px-3 text-sm text-brand-blue"
                            >
                                {previousWeeks.length === 0 && (
                                    <option value="">No previous weeks</option>
                                )}
                                {previousWeeks.map((week) => (
                                    <option key={week.start} value={week.start}>
                                        {deliveryWeekRange(week)}
                                    </option>
                                ))}
                            </select>
                        </div>
                    )}
                </fieldset>
                <div className="space-y-1.5">
                    <Label
                        htmlFor="handover-route"
                        className="text-sm text-brand-blue"
                    >
                        Approved Route
                    </Label>
                    <SearchOptions
                        key={filters.week + filters.week_start}
                        id="handover-route"
                        value={filters.assignment}
                        floating
                        placeholder="Select a route"
                        options={routes.map((route) => ({
                            value: route.assign_id,
                            label:
                                route.route_name +
                                ' - ' +
                                deliveryDate(route.schedule_date) +
                                (route.vehicle_number
                                    ? ' - ' + route.vehicle_number
                                    : ''),
                        }))}
                        onChange={(assignment) =>
                            apply({ assignment, stock: '', search: '' })
                        }
                    />
                    {routes.length === 0 && (
                        <p className="text-xs text-ash-600">
                            No approved routes for this delivery week.
                        </p>
                    )}
                </div>
                <fieldset>
                    <legend className="mb-1.5 text-sm font-medium text-brand-blue">
                        Handover direction
                    </legend>
                    <div className="grid grid-cols-2 gap-1 rounded-xl bg-ash-100 p-1">
                        {(
                            [
                                {
                                    value: 'delivery',
                                    label: 'New Stock Delivery',
                                    icon: ArrowRight,
                                },
                                {
                                    value: 'collection',
                                    label: 'Previous Stock Collection',
                                    icon: ArrowLeft,
                                },
                            ] as const
                        ).map((direction) => (
                            <Button
                                type="button"
                                variant="ghost"
                                key={direction.value}
                                aria-pressed={section === direction.value}
                                onClick={() => setSection(direction.value)}
                                className={cn(
                                    'h-auto min-h-12 gap-1.5 rounded-lg px-2 py-2 text-xs leading-snug whitespace-normal shadow-none sm:text-sm',
                                    section === direction.value
                                        ? 'bg-brand-blue text-white hover:bg-brand-blue-hover hover:text-white'
                                        : 'bg-white text-brand-blue hover:bg-brand-blue-light hover:text-brand-blue',
                                )}
                            >
                                <direction.icon
                                    aria-hidden="true"
                                    className="size-4 shrink-0"
                                />
                                <span className="min-w-0">
                                    {direction.label}
                                </span>
                            </Button>
                        ))}
                    </div>
                </fieldset>
                {filters.assignment && (
                    <div className="space-y-1.5">
                        <Label
                            htmlFor="handover-worker-search"
                            className="text-sm text-brand-blue"
                        >
                            Worker / NET
                        </Label>
                        <SearchOptions
                            key={filters.assignment}
                            id="handover-worker-search"
                            floating
                            placeholder="Select Worker or NET"
                            value={
                                workerOptions.find(
                                    (option) =>
                                        option.stock === filters.stock &&
                                        option.search === filters.search,
                                )?.value ?? ''
                            }
                            options={[
                                { value: '', label: 'All Workers / NETs' },
                                ...workerOptions,
                            ]}
                            onChange={(value) => {
                                const option = workerOptions.find(
                                    (option) => option.value === value,
                                );
                                apply({
                                    stock: option?.stock ?? '',
                                    search: option?.search ?? '',
                                });
                            }}
                        />
                    </div>
                )}
            </form>
            {companyReturn?.all_stops_completed && filters.assignment && (
                <CompanyReturnPanel
                    data={companyReturn}
                    assignment={filters.assignment}
                    canArrive={returnArrivalAllowed}
                    simulationAllowed={simulationAllowed}
                />
            )}
            {section === 'collection' &&
            companyReturn?.all_stops_completed &&
            companyReturn.totals.collected > 0 ? (
                <p className="text-sm text-ash-600">
                    Worker collections are finalized. Company return and receipt
                    history are shown above.
                </p>
            ) : section === 'collection' && filters.assignment ? (
                <div className="space-y-3">
                    {Object.entries(completion.errors).map(([key, error]) => (
                        <p
                            key={key}
                            role="alert"
                            className="rounded-lg bg-brand-red-light p-3 text-sm text-brand-red"
                        >
                            {error}
                        </p>
                    ))}
                    <PreviousStockCards
                        cards={collectionStocks}
                        renderAction={(collection) => {
                            const delivery = stocks.data.find(
                                (card) =>
                                    card.employee_code ===
                                    collection.employee_code,
                            );
                            return delivery?.stopDeliveryReady ? (
                                <Button
                                    className="w-full"
                                    disabled={completion.processing}
                                    onClick={() => completeStop(delivery)}
                                >
                                    Complete Stop
                                </Button>
                            ) : null;
                        }}
                    />
                </div>
            ) : !filters.assignment ? (
                <div className="rounded-2xl border border-ash-200 bg-white p-6 text-center text-sm text-ash-600">
                    Select an approved route to view its stocks and receipts.
                </div>
            ) : (
                <section
                    id="stock-batches"
                    aria-label="Filtered Worker stocks"
                    className="space-y-3"
                >
                    {Object.entries(completion.errors).map(([key, error]) => (
                        <p
                            role="alert"
                            key={key}
                            className="rounded-lg border border-brand-red/30 bg-brand-red/5 p-3 text-sm text-brand-red"
                        >
                            {error}
                        </p>
                    ))}
                    {stocks.data.length === 0 && (
                        <div className="rounded-2xl border border-ash-200 bg-white p-6 text-center">
                            <PackageCheck
                                className="mx-auto mb-3 size-8 text-ash-400"
                                aria-hidden="true"
                            />
                            <h2 className="font-semibold text-brand-blue">
                                No stocks match these filters
                            </h2>
                            <p className="mt-2 text-sm text-ash-600">
                                Company receipts and Worker handovers appear
                                here for your approved routes, including future
                                journeys. Try All Weeks or clear the search.
                            </p>
                        </div>
                    )}
                    {stocks.data.map((card) => {
                        const progress = workerDeliveryProgress(card);
                        return (
                            <article
                                key={`${card.assignment_id}-${card.stock_id}`}
                                className="space-y-3 rounded-2xl border border-ash-200 bg-white p-4 sm:p-5"
                            >
                                <header className="flex flex-wrap items-start justify-between gap-2">
                                    <div className="min-w-0 flex-1">
                                        <h2 className="text-base leading-snug font-semibold break-words text-brand-blue">
                                            {card.worker_name}
                                        </h2>
                                        <p className="mt-1 font-mono text-xs text-ash-500">
                                            {card.employee_code}
                                        </p>
                                    </div>
                                    <div className="flex max-w-full flex-wrap gap-2 sm:max-w-[55%] sm:justify-end">
                                        <span
                                            className={cn(
                                                'rounded-xl px-2.5 py-1.5 text-xs',
                                                progress.tone === 'complete'
                                                    ? 'bg-green-50 text-green-700'
                                                    : progress.tone ===
                                                        'warning'
                                                      ? 'bg-brand-red-light text-brand-red'
                                                      : 'bg-brand-blue-light text-brand-blue',
                                            )}
                                        >
                                            <span className="block text-[10px] font-medium opacity-75">
                                                Current State
                                            </span>
                                            <span className="font-semibold">
                                                {progress.current}
                                            </span>
                                        </span>
                                        <span className="rounded-xl border border-ash-200 bg-ash-50 px-2.5 py-1.5 text-xs text-brand-blue">
                                            <span className="block text-[10px] font-medium text-ash-600">
                                                Next Step
                                            </span>
                                            <span className="font-semibold">
                                                {progress.next}
                                            </span>
                                        </span>
                                    </div>
                                </header>
                                <div className="space-y-1 text-sm">
                                    <p className="break-words text-ash-600">
                                        {card.route_name}
                                    </p>
                                    <p className="flex items-center gap-1.5 text-ash-500">
                                        <CalendarDays
                                            className="size-3.5 shrink-0"
                                            aria-hidden="true"
                                        />
                                        {deliveryDate(card.schedule_date)}
                                    </p>
                                    <p className="font-medium break-words text-brand-blue">
                                        {card.type_name || 'NET stock'}
                                    </p>
                                </div>
                                <section
                                    aria-label="Worker Delivery"
                                    className="space-y-2"
                                >
                                    <h3 className="text-sm font-semibold text-brand-blue">
                                        Worker Delivery
                                    </h3>
                                    <dl className="grid grid-cols-2 gap-3 rounded-xl bg-ash-50 p-3 text-center sm:grid-cols-4">
                                        {[
                                            ['With Driver', card.withDriver],
                                            [
                                                'Awaiting Worker',
                                                card.awaitingWorker,
                                            ],
                                            [
                                                'Worker Confirmed',
                                                card.delivered,
                                            ],
                                            [
                                                'Not Received by Worker',
                                                card.workerNotReceived,
                                            ],
                                        ].map(([label, count]) => (
                                            <div key={label}>
                                                <dt className="text-[11px] leading-snug text-ash-600">
                                                    {label}
                                                </dt>
                                                <dd className="mt-1 text-lg font-semibold text-brand-blue">
                                                    {count}
                                                </dd>
                                            </div>
                                        ))}
                                    </dl>
                                </section>
                                <PendingStockReceipts
                                    providedOffers={card.pendingOffers}
                                    compact
                                />
                                <details className="rounded-lg border border-ash-200 p-3 text-sm">
                                    <summary className="cursor-pointer font-medium text-brand-blue">
                                        Company &rarr; Driver &middot; Receipt
                                        History
                                    </summary>
                                    <p className="mt-2 text-xs text-ash-600">
                                        Historical Company receipts, separate
                                        from Worker delivery.
                                    </p>
                                    {card.receiptHistory.length === 0 && (
                                        <p className="mt-2 text-ash-600">
                                            No finalized Company receipt yet.
                                        </p>
                                    )}
                                    {card.receiptHistory.map((receipt) => (
                                        <div
                                            key={receipt.handover_id}
                                            className="mt-3 space-y-2 border-t border-ash-100 pt-3"
                                        >
                                            <p className="font-medium">
                                                {receipt.status === 'completed'
                                                    ? 'Full Receipt'
                                                    : receipt.status ===
                                                        'partial'
                                                      ? 'Partial Receipt'
                                                      : 'No NETs Received'}{' '}
                                                &mdash;{' '}
                                                {receipt.received.length}{' '}
                                                received,{' '}
                                                {receipt.not_received.length}{' '}
                                                not received
                                            </p>
                                            <p className="text-xs text-ash-600">
                                                Offered: {receipt.offered}{' '}
                                                &middot; Verified received:{' '}
                                                {receipt.received.length}{' '}
                                                &middot; Explicitly not
                                                received:{' '}
                                                {receipt.not_received.length}
                                            </p>
                                            <p className="text-xs text-ash-600">
                                                Verified by Driver &middot;{' '}
                                                {receiptConfirmationTime(
                                                    receipt.confirmed_at,
                                                )}
                                            </p>
                                            <details>
                                                <summary className="cursor-pointer text-xs font-medium text-brand-blue">
                                                    View NET numbers
                                                </summary>
                                                <p className="mt-2 break-words">
                                                    Received:{' '}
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
                                <div className="space-y-2 border-t border-ash-100 pt-3">
                                    {card.awaitingWorker > 0 && (
                                        <p
                                            role="status"
                                            className="text-sm font-medium text-brand-blue"
                                        >
                                            Awaiting Worker Verification
                                        </p>
                                    )}
                                    {card.stopDeliveryReady && (
                                        <Button
                                            type="button"
                                            disabled={completion.processing}
                                            onClick={() => completeStop(card)}
                                            className="w-full bg-brand-blue text-white hover:bg-brand-blue-hover dark:hover:bg-brand-blue-hover"
                                        >
                                            {completion.processing
                                                ? 'Completing Stop...'
                                                : 'Complete Stop'}
                                        </Button>
                                    )}
                                    {card.deliveryItems.length > 0 && (
                                        <Button
                                            className="w-full"
                                            onClick={() => setOffering(card)}
                                        >
                                            <ArrowUpFromLine
                                                className="size-4"
                                                aria-hidden="true"
                                            />
                                            Offer NETs to Worker
                                        </Button>
                                    )}
                                </div>
                            </article>
                        );
                    })}
                </section>
            )}
            {section === 'delivery' &&
                filters.assignment &&
                stocks.last_page > 1 && (
                    <nav
                        aria-label="Handover stock pages"
                        className="flex items-center justify-between gap-2"
                    >
                        {stocks.prev_page_url ? (
                            <Button asChild variant="outline">
                                <Link
                                    preserveScroll
                                    href={stocks.prev_page_url}
                                >
                                    Previous
                                </Link>
                            </Button>
                        ) : (
                            <Button variant="outline" disabled>
                                Previous
                            </Button>
                        )}
                        <span className="text-xs text-ash-600">
                            Page {stocks.current_page} of {stocks.last_page}
                        </span>
                        {stocks.next_page_url ? (
                            <Button asChild variant="outline">
                                <Link
                                    preserveScroll
                                    href={stocks.next_page_url}
                                >
                                    Next
                                </Link>
                            </Button>
                        ) : (
                            <Button variant="outline" disabled>
                                Next
                            </Button>
                        )}
                    </nav>
                )}
            {section === 'delivery' && filters.assignment && (
                <div className="fixed inset-x-0 bottom-[calc(4rem+max(0.5rem,env(safe-area-inset-bottom)))] z-20 border-t border-ash-200 bg-white/95 px-4 py-3 backdrop-blur-sm">
                    <div className="mx-auto max-w-3xl">
                        <Button
                            asChild
                            className="h-12 w-full bg-brand-blue text-white hover:bg-brand-blue-hover dark:hover:bg-brand-blue-hover"
                        >
                            <Link
                                href={
                                    '/driver/routes?' +
                                    new URLSearchParams({
                                        week: filters.week,
                                        week_start: filters.week_start,
                                        assignment: filters.assignment,
                                    })
                                }
                            >
                                Open Routes
                            </Link>
                        </Button>
                    </div>
                </div>
            )}
            {offering && (
                <WorkerNetOffer
                    key={`${offering.assignment_id}-${offering.stock_id}`}
                    assignment={offering.assignment_id}
                    stock={offering.stock_id}
                    worker={offering.worker_name}
                    items={offering.deliveryItems}
                    visitId={offering.visit_id}
                    navigation={navigation}
                    onClose={() => setOffering(null)}
                />
            )}
        </div>
    );
}
