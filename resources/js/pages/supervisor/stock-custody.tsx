import DirectoryPage from '@/components/application/directory-page';
import { Head, router, useForm, usePoll } from '@inertiajs/react';
import {
    useCallback,
    useEffect,
    useRef,
    useState,
    type FormEvent,
} from 'react';
import { ArrowRightLeft, History, PackageCheck, Search } from 'lucide-react';
import CustodyReceiptHistory from '@/components/application/custody-receipt-history';
import CompanyReturnPanel, {
    type CompanyReturnData,
} from '@/components/application/company-return-panel';
import PendingStockReceipts, {
    type ReceiptOffer,
} from '@/components/application/pending-stock-receipts';
import PreviousStockCards, {
    type CollectionCard,
} from '@/components/application/previous-stock-cards';
import { custodyStateLabel, type CustodyReceipt } from '@/lib/custody-history';
import StockCustodyController from '@/actions/App/Http/Controllers/Supervisor/StockCustodyController';
import SearchOptions from '@/components/accounts/search-options';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type Period = { start: string; end: string };
type Week = 'current' | 'upcoming' | 'previous' | 'all';
type Mode = 'issue' | 'receive';
type Route = {
    assign_id: string;
    route_name: string;
    driver_name: string;
    vehicle_number: string;
    schedule_date: string;
};
type Stock = {
    stock_id: string;
    worker_name: string;
    employee_code: string;
    type_name: string;
    quantity: number;
    sequence: number;
    eligible_ids: string[];
    not_received_numbers: string[];
    custody_status:
        | 'At Company'
        | 'Pending Driver Confirmation'
        | 'With Driver'
        | 'Pending Worker Confirmation'
        | 'With Worker'
        | 'Partial Receipt / Mixed Custody'
        | 'Mixed Custody'
        | 'Needs Review';
    custody_counts: {
        company: number;
        driver: number;
        worker: number;
        pending: number;
        review: number;
    };
};
type Detail = {
    history: CustodyReceipt[];
    stock: Stock;
    route: { route_name: string; driver_name: string; vehicle_number: string };
    items: { item_id: string; net_number: string; eligible: boolean }[];
};
type Props = {
    pendingCompanyReturns: ReceiptOffer[];
    companyReturn: CompanyReturnData | null;
    collectionStocks: CollectionCard[];
    zone: { zone_name: string } | null;
    weeks: {
        current: Period | null;
        upcoming: Period | null;
        previous: Period[];
    };
    viewingPeriod: Period | null;
    filters: {
        week: Week;
        week_start: string;
        mode: Mode;
        assignment: string;
        search: string;
    };
    routes: Route[];
    selectedRoute: (Route & { can_issue: boolean }) | null;
    stocks: {
        data: Stock[];
        total: number;
        current_page: number;
        last_page: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    } | null;
};
const date = (value: string) => value.split('-').reverse().join('/');
const custodyBadge: Record<Stock['custody_status'], string> = {
    'At Company': 'bg-ash-100 text-ash-700',
    'Pending Driver Confirmation': 'bg-amber-50 text-amber-700',
    'With Driver': 'bg-brand-blue-light text-brand-blue',
    'Pending Worker Confirmation': 'bg-amber-50 text-amber-700',
    'With Worker': 'bg-green-50 text-green-700',
    'Partial Receipt / Mixed Custody': 'bg-brand-red-light text-brand-red',
    'Mixed Custody': 'bg-orange-50 text-orange-700',
    'Needs Review': 'bg-brand-red-light text-brand-red',
};

export default function StockCustody({
    zone,
    weeks,
    viewingPeriod,
    filters,
    routes,
    selectedRoute,
    stocks,
    collectionStocks,
    pendingCompanyReturns,
    companyReturn,
}: Props) {
    const [search, setSearch] = useState(filters.search);
    const [week, setWeek] = useState(filters.week);
    const [previous, setPrevious] = useState(filters.week_start);
    const [mode, setMode] = useState(filters.mode);
    const [assignment, setAssignment] = useState(filters.assignment);
    const [opened, setOpened] = useState(false);
    const [historyMode, setHistoryMode] = useState(false);
    const [detail, setDetail] = useState<Detail | null>(null);
    const [failure, setFailure] = useState('');
    const request = useRef<AbortController | null>(null);
    const submitting = useRef(false);
    const form = useForm({
        submission_id: '',
        item_ids: [] as string[],
        confirmed: false,
    });
    const refreshEnabled =
        selectedRoute !== null &&
        filters.mode === 'issue' &&
        !opened &&
        !form.processing;
    const awaitingTransfer =
        refreshEnabled &&
        stocks?.data.some(
            (stock) =>
                stock.custody_counts.pending > 0 ||
                stock.custody_counts.driver > 0,
        );
    const { start, stop } = usePoll(
        15000,
        { only: ['stocks', 'selectedRoute'] },
        {
            autoStart: false,
            background: 'pause',
            mode: 'rest',
        },
    );
    useEffect(() => {
        if (awaitingTransfer) start();
        else stop();
        return stop;
    }, [awaitingTransfer, start, stop]);
    useEffect(() => {
        if (!refreshEnabled || awaitingTransfer) return;
        const refresh = () => {
            if (document.visibilityState === 'visible') {
                router.reload({ only: ['stocks', 'selectedRoute'] });
            }
        };
        window.addEventListener('focus', refresh);
        return () => window.removeEventListener('focus', refresh);
    }, [refreshEnabled, awaitingTransfer]);
    useEffect(() => () => request.current?.abort(), []);

    function filter(changes: Partial<Props['filters']> = {}) {
        const selection = {
            search,
            week,
            week_start: previous,
            mode,
            assignment,
            ...changes,
        };
        router.get(
            StockCustodyController.index.url(),
            {
                search: selection.search,
                week: selection.week,
                mode: selection.mode,
                ...(selection.assignment
                    ? { assignment: selection.assignment }
                    : {}),
                ...(selection.week === 'previous' && selection.week_start
                    ? { week_start: selection.week_start }
                    : {}),
            },
            { preserveState: true, preserveScroll: true, replace: true },
        );
    }
    function selectWeek(value: Week, start?: string) {
        const history =
            value === 'previous'
                ? (start ?? (previous || weeks.previous[0]?.start || ''))
                : '';
        setWeek(value);
        setPrevious(history);
        setAssignment('');
        filter({ week: value, week_start: history, assignment: '' });
    }
    function close() {
        if (submitting.current || form.processing) return;
        request.current?.abort();
        setOpened(false);
        setDetail(null);
    }
    const { setData, clearErrors } = form;
    const open = useCallback(
        async (stock: Stock, history = false) => {
            if (!selectedRoute) return;
            request.current?.abort();
            const controller = new AbortController();
            request.current = controller;
            setOpened(true);
            setHistoryMode(history);
            setDetail(null);
            setFailure('');
            clearErrors();
            try {
                const response = await fetch(
                    StockCustodyController.details.url({
                        assignment: selectedRoute.assign_id,
                        stock: stock.stock_id,
                    }),
                    {
                        credentials: 'same-origin',
                        headers: { Accept: 'application/json' },
                        signal: controller.signal,
                    },
                );
                if (!response.ok)
                    throw new Error(
                        'This stock is no longer available. Close and refresh the page.',
                    );
                const data: Detail = await response.json();
                if (controller.signal.aborted) return;
                setDetail(data);
                if (!history)
                    setData({
                        submission_id: crypto.randomUUID(),
                        item_ids: [...data.stock.eligible_ids],
                        confirmed: false,
                    });
            } catch (error) {
                if (!controller.signal.aborted)
                    setFailure(
                        error instanceof Error
                            ? error.message
                            : 'Unable to load NETs.',
                    );
            }
        },
        [selectedRoute, clearErrors, setData],
    );
    function submit(event: FormEvent) {
        event.preventDefault();
        if (
            !detail ||
            !selectedRoute ||
            submitting.current ||
            form.processing ||
            !form.data.confirmed ||
            !form.data.item_ids.length
        )
            return;
        submitting.current = true;
        form.post(
            StockCustodyController.issue.url({
                assignment: selectedRoute.assign_id,
                stock: detail.stock.stock_id,
            }),
            {
                preserveScroll: true,
                onSuccess: () => {
                    setOpened(false);
                    setDetail(null);
                    form.reset();
                },
                onFinish: () => {
                    submitting.current = false;
                },
            },
        );
    }

    return (
        <>
            <Head title="Stock Custody" />
            <DirectoryPage>
                <header>
                    <h1 className="text-2xl font-semibold tracking-tight text-brand-blue md:text-3xl">
                        Stock Custody
                    </h1>
                    {zone && (
                        <p className="mt-1 text-sm text-ash-500">
                            {zone.zone_name}
                        </p>
                    )}
                </header>
                {!zone ? (
                    <div className="rounded-2xl border border-ash-200 bg-white p-8 text-center text-ash-600">
                        You do not currently have an effective zone assignment.
                    </div>
                ) : (
                    <>
                        <form
                            onSubmit={(event) => {
                                event.preventDefault();
                                filter();
                            }}
                            className="space-y-4 rounded-2xl border border-ash-200 bg-white p-5"
                        >
                            <div
                                className="grid grid-cols-2 gap-2 md:grid-cols-[1fr_1fr_1fr_0.7fr]"
                                role="group"
                                aria-label="Delivery week"
                            >
                                {(
                                    [
                                        ['previous', 'Previous Weeks'],
                                        ['current', 'Current Week'],
                                        ['upcoming', 'Upcoming Week'],
                                        ['all', 'All Weeks'],
                                    ] as const
                                ).map(([value, label]) => {
                                    const period =
                                        value === 'current'
                                            ? weeks.current
                                            : value === 'upcoming'
                                              ? weeks.upcoming
                                              : value === 'previous'
                                                ? (weeks.previous.find(
                                                      (entry) =>
                                                          entry.start ===
                                                          previous,
                                                  ) ?? weeks.previous[0])
                                                : null;
                                    return (
                                        <Button
                                            key={value}
                                            type="button"
                                            variant={
                                                week === value
                                                    ? 'default'
                                                    : 'outline'
                                            }
                                            aria-pressed={week === value}
                                            onClick={() => selectWeek(value)}
                                            className="h-auto min-h-16 flex-col gap-1 px-3 py-3"
                                        >
                                            <span>{label}</span>
                                            <span className="text-xs font-normal opacity-80">
                                                {period
                                                    ? `${date(period.start)} – ${date(period.end)}`
                                                    : value === 'all'
                                                      ? 'Every week'
                                                      : 'No previous weeks'}
                                            </span>
                                        </Button>
                                    );
                                })}
                            </div>
                            {week === 'previous' && (
                                <div className="max-w-sm space-y-1">
                                    <Label htmlFor="custody-previous-week">
                                        Previous delivery week
                                    </Label>
                                    <SearchOptions
                                        id="custody-previous-week"
                                        value={previous}
                                        floating
                                        options={weeks.previous.map(
                                            (period) => ({
                                                value: period.start,
                                                label: `${date(period.start)} – ${date(period.end)}`,
                                            }),
                                        )}
                                        placeholder="Select previous week"
                                        onChange={(value) =>
                                            selectWeek('previous', value)
                                        }
                                    />
                                </div>
                            )}
                            {viewingPeriod && (
                                <p className="text-xs text-ash-500">
                                    {date(viewingPeriod.start)} –{' '}
                                    {date(viewingPeriod.end)}
                                </p>
                            )}
                            <div className="grid items-end gap-4 border-t border-ash-100 pt-4 lg:grid-cols-[minmax(0,1.4fr)_minmax(0,1fr)]">
                                <div className="min-w-0 space-y-2">
                                    <Label htmlFor="custody-route">
                                        Approved Route
                                    </Label>
                                    <SearchOptions
                                        id="custody-route"
                                        value={assignment}
                                        floating
                                        placeholder={
                                            routes.length
                                                ? 'Select an approved route'
                                                : 'No approved routes for this week'
                                        }
                                        options={routes.map((route) => ({
                                            value: route.assign_id,
                                            label: `${route.route_name} · ${route.driver_name} · ${date(route.schedule_date)}`,
                                        }))}
                                        onChange={(value) => {
                                            setAssignment(value);
                                            filter({ assignment: value });
                                        }}
                                    />
                                </div>
                                <div
                                    className="grid grid-cols-2 gap-2"
                                    role="group"
                                    aria-label="Custody mode"
                                >
                                    {(
                                        [
                                            ['issue', 'Issue to Driver'],
                                            ['receive', 'Receive from Driver'],
                                        ] as const
                                    ).map(([value, label]) => (
                                        <Button
                                            key={value}
                                            type="button"
                                            variant={
                                                mode === value
                                                    ? 'default'
                                                    : 'outline'
                                            }
                                            aria-pressed={mode === value}
                                            onClick={() => {
                                                setMode(value);
                                                filter({ mode: value });
                                            }}
                                            className="min-h-11 whitespace-normal"
                                        >
                                            {label}
                                        </Button>
                                    ))}
                                </div>
                            </div>
                            <div className="flex flex-wrap items-end gap-3">
                                <div className="min-w-48 flex-1 space-y-2">
                                    <Label htmlFor="custody-search">
                                        Search stocks
                                    </Label>
                                    <Input
                                        id="custody-search"
                                        value={search}
                                        onChange={(event) =>
                                            setSearch(event.target.value)
                                        }
                                        placeholder="Worker, employee code, stock or NET number"
                                    />
                                </div>
                                <Button type="submit" variant="outline">
                                    <Search className="size-4" />
                                    Apply filters
                                </Button>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    onClick={() => {
                                        setSearch('');
                                        filter({ search: '' });
                                    }}
                                >
                                    Clear search
                                </Button>
                            </div>
                        </form>
                        <div className="application-results space-y-4 px-1 pb-2">
                            {selectedRoute &&
                                collectionStocks.length > 0 &&
                                !(
                                    companyReturn?.all_stops_completed &&
                                    companyReturn.totals.collected > 0
                                ) && (
                                    <PreviousStockCards
                                        cards={collectionStocks}
                                        verify={false}
                                    />
                                )}
                            <section
                                className="space-y-3"
                                aria-label="Pending Company Returns"
                            >
                                <h2 className="font-semibold text-brand-blue">
                                    Pending Company Returns
                                </h2>
                                <PendingStockReceipts
                                    providedOffers={pendingCompanyReturns}
                                    hideHeading
                                    compactButtonLabel="Verify Return"
                                />
                                {pendingCompanyReturns.length === 0 && (
                                    <p className="text-sm text-ash-600">
                                        No Company returns await your receipt
                                        for these filters.
                                    </p>
                                )}
                            </section>
                            {selectedRoute &&
                                companyReturn?.all_stops_completed && (
                                    <CompanyReturnPanel
                                        data={companyReturn}
                                        assignment={selectedRoute.assign_id}
                                        readOnly
                                    />
                                )}
                            {!selectedRoute ? (
                                <Empty>
                                    Select an approved route to view its stocks.
                                </Empty>
                            ) : mode === 'receive' ? (
                                <Empty>
                                    Review Pending Company Returns above.
                                    Physical receipt preserves manufacturing
                                    status and is separate from quality
                                    inspection.
                                </Empty>
                            ) : (
                                <>
                                    <div className="text-sm text-ash-600">
                                        <span className="font-medium text-brand-blue">
                                            {selectedRoute.route_name}
                                        </span>{' '}
                                        · {selectedRoute.driver_name} ·{' '}
                                        {selectedRoute.vehicle_number}
                                    </div>
                                    {!selectedRoute.can_issue && (
                                        <p className="text-sm text-brand-red">
                                            Issuing is unavailable: the journey
                                            has started, the date has passed, or
                                            the assigned Driver or vehicle is
                                            not eligible.
                                        </p>
                                    )}
                                    <div className="grid gap-4 xl:grid-cols-2">
                                        {stocks?.data.map((stock) => (
                                            <article
                                                key={stock.stock_id}
                                                className="rounded-2xl border border-ash-200 bg-white p-5"
                                            >
                                                <div className="flex items-start justify-between gap-3">
                                                    <div className="min-w-0">
                                                        <h2 className="font-semibold text-brand-blue">
                                                            {stock.sequence}.{' '}
                                                            {stock.worker_name}
                                                        </h2>
                                                        <p className="mt-1 text-xs text-ash-500">
                                                            {
                                                                stock.employee_code
                                                            }
                                                        </p>
                                                    </div>
                                                    <span
                                                        className={`max-w-[55%] shrink-0 rounded-md px-2 py-1 text-center text-xs font-medium ${custodyBadge[stock.custody_status]}`}
                                                    >
                                                        {custodyStateLabel(
                                                            stock.custody_counts,
                                                            stock.custody_status,
                                                        )}
                                                    </span>
                                                </div>
                                                <dl className="mt-3 grid grid-cols-2 gap-3 text-sm">
                                                    <div>
                                                        <dt className="text-ash-500">
                                                            Net Type
                                                        </dt>
                                                        <dd className="mt-1 font-medium">
                                                            {stock.type_name}
                                                        </dd>
                                                    </div>
                                                    <div>
                                                        <dt className="text-ash-500">
                                                            Quantity
                                                        </dt>
                                                        <dd className="mt-1 font-medium">
                                                            {stock.quantity}
                                                        </dd>
                                                    </div>
                                                </dl>
                                                {stock.not_received_numbers
                                                    .length > 0 && (
                                                    <details className="mt-3 rounded-lg bg-brand-red-light p-3 text-sm text-brand-red">
                                                        <summary className="cursor-pointer font-medium">
                                                            Not Received:{' '}
                                                            {
                                                                stock
                                                                    .not_received_numbers
                                                                    .length
                                                            }
                                                        </summary>
                                                        <p className="mt-2 font-mono break-words">
                                                            {stock.not_received_numbers.join(
                                                                ', ',
                                                            )}
                                                        </p>
                                                        <p className="mt-1 text-xs">
                                                            Finalized receipt.
                                                            These NETs remain at
                                                            Company; they cannot
                                                            be offered again in
                                                            this delivery.
                                                        </p>
                                                    </details>
                                                )}
                                                <div className="mt-3 flex flex-wrap items-center justify-between gap-3 border-t border-ash-100 pt-3">
                                                    <p className="text-xs text-ash-500">
                                                        Company:{' '}
                                                        {
                                                            stock.custody_counts
                                                                .company
                                                        }{' '}
                                                        &middot; Driver:{' '}
                                                        {
                                                            stock.custody_counts
                                                                .driver
                                                        }{' '}
                                                        &middot; Worker:{' '}
                                                        {
                                                            stock.custody_counts
                                                                .worker
                                                        }{' '}
                                                        &middot; Pending:{' '}
                                                        {
                                                            stock.custody_counts
                                                                .pending
                                                        }
                                                        {stock.custody_counts
                                                            .review > 0 && (
                                                            <>
                                                                {' '}
                                                                &middot; Review:{' '}
                                                                {
                                                                    stock
                                                                        .custody_counts
                                                                        .review
                                                                }
                                                            </>
                                                        )}
                                                    </p>
                                                    <Button
                                                        size="sm"
                                                        variant="outline"
                                                        onClick={() =>
                                                            void open(
                                                                stock,
                                                                true,
                                                            )
                                                        }
                                                    >
                                                        <History className="size-4" />
                                                        History
                                                    </Button>
                                                    {stock.eligible_ids.length >
                                                        0 && (
                                                        <Button
                                                            size="sm"
                                                            onClick={() =>
                                                                void open(stock)
                                                            }
                                                        >
                                                            <PackageCheck className="size-4" />
                                                            Offer NETs to Driver
                                                        </Button>
                                                    )}
                                                </div>
                                            </article>
                                        ))}
                                    </div>
                                    {stocks?.data.length === 0 && (
                                        <Empty>
                                            No stocks match this route and
                                            search.
                                        </Empty>
                                    )}
                                    {stocks && stocks.last_page > 1 && (
                                        <div className="flex items-center justify-between gap-3 text-sm">
                                            <p className="text-ash-500">
                                                {stocks.total} stocks · Page{' '}
                                                {stocks.current_page} of{' '}
                                                {stocks.last_page}
                                            </p>
                                            <div className="flex gap-2">
                                                <Button
                                                    variant="outline"
                                                    disabled={
                                                        !stocks.prev_page_url
                                                    }
                                                    onClick={() =>
                                                        stocks.prev_page_url &&
                                                        router.get(
                                                            stocks.prev_page_url,
                                                        )
                                                    }
                                                >
                                                    Previous
                                                </Button>
                                                <Button
                                                    variant="outline"
                                                    disabled={
                                                        !stocks.next_page_url
                                                    }
                                                    onClick={() =>
                                                        stocks.next_page_url &&
                                                        router.get(
                                                            stocks.next_page_url,
                                                        )
                                                    }
                                                >
                                                    Next
                                                </Button>
                                            </div>
                                        </div>
                                    )}
                                </>
                            )}
                        </div>
                    </>
                )}
            </DirectoryPage>
            <Dialog
                open={opened && !historyMode}
                onOpenChange={(value) => {
                    if (!value) close();
                }}
            >
                <DialogContent className="application-shell flex max-h-[90dvh] flex-col overflow-hidden rounded-2xl border border-ash-200 bg-white p-0 text-brand-blue shadow-xl sm:max-w-2xl [&>button]:text-ash-500">
                    <DialogHeader className="shrink-0 border-b border-ash-100 p-5 pr-12">
                        <DialogTitle>Offer NETs to Driver</DialogTitle>
                        <DialogDescription className="text-ash-600">
                            Select NETs to offer. Custody remains with the
                            company until the Driver independently confirms
                            receipt.
                        </DialogDescription>
                    </DialogHeader>
                    {!detail ? (
                        <p role="status" className="p-5 text-sm text-ash-600">
                            {failure || 'Loading NETs…'}
                        </p>
                    ) : (
                        <form
                            onSubmit={submit}
                            className="flex min-h-0 flex-col"
                        >
                            <div className="account-dialog-scroll min-h-0 space-y-4 overflow-y-auto p-5">
                                <dl className="grid grid-cols-2 gap-3 text-sm">
                                    <div className="col-span-2">
                                        <dt className="text-ash-500">Route</dt>
                                        <dd className="mt-1 font-medium">
                                            {detail.route.route_name}
                                        </dd>
                                    </div>
                                    <div>
                                        <dt className="text-ash-500">Driver</dt>
                                        <dd className="mt-1 font-medium">
                                            {detail.route.driver_name}
                                        </dd>
                                    </div>
                                    <div>
                                        <dt className="text-ash-500">Worker</dt>
                                        <dd className="mt-1 font-medium">
                                            {detail.stock.worker_name}
                                        </dd>
                                    </div>
                                    <div>
                                        <dt className="text-ash-500">
                                            Net Type
                                        </dt>
                                        <dd className="mt-1 font-medium">
                                            {detail.stock.type_name}
                                        </dd>
                                    </div>
                                    <div>
                                        <dt className="text-ash-500">Stock</dt>
                                        <dd className="mt-1 font-mono text-xs break-all">
                                            {detail.stock.stock_id}
                                        </dd>
                                    </div>
                                </dl>
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <p className="text-sm">
                                        Selected {form.data.item_ids.length} /{' '}
                                        {detail.stock.eligible_ids.length}{' '}
                                        eligible NETs
                                    </p>
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="sm"
                                        disabled={form.processing}
                                        onClick={() =>
                                            form.setData(
                                                'item_ids',
                                                form.data.item_ids.length ===
                                                    detail.stock.eligible_ids
                                                        .length
                                                    ? []
                                                    : [
                                                          ...detail.stock
                                                              .eligible_ids,
                                                      ],
                                            )
                                        }
                                    >
                                        {form.data.item_ids.length ===
                                        detail.stock.eligible_ids.length
                                            ? 'Deselect All'
                                            : 'Select All'}
                                    </Button>
                                </div>
                                <div className="grid gap-2 sm:grid-cols-2">
                                    {detail.items.map((item) => (
                                        <label
                                            key={item.item_id}
                                            htmlFor={'net-' + item.item_id}
                                            className={`flex min-h-11 items-center gap-3 rounded-lg border px-3 py-2 text-sm ${!item.eligible ? 'border-ash-100 bg-ash-50 text-ash-400' : 'border-ash-200'}`}
                                        >
                                            <Checkbox
                                                id={'net-' + item.item_id}
                                                className="data-[state=checked]:border-green-600 data-[state=checked]:bg-green-600 data-[state=checked]:text-white"
                                                checked={form.data.item_ids.includes(
                                                    item.item_id,
                                                )}
                                                disabled={
                                                    !item.eligible ||
                                                    form.processing
                                                }
                                                onCheckedChange={(checked) =>
                                                    form.setData(
                                                        'item_ids',
                                                        checked === true
                                                            ? [
                                                                  ...form.data
                                                                      .item_ids,
                                                                  item.item_id,
                                                              ]
                                                            : form.data.item_ids.filter(
                                                                  (id) =>
                                                                      id !==
                                                                      item.item_id,
                                                              ),
                                                    )
                                                }
                                            />
                                            <span className="font-mono text-xs">
                                                {item.net_number}
                                            </span>
                                            {!item.eligible && (
                                                <span className="ml-auto text-xs">
                                                    Unavailable
                                                </span>
                                            )}
                                        </label>
                                    ))}
                                </div>
                                <label
                                    htmlFor="custody-confirm"
                                    className="flex min-h-11 items-center gap-3 rounded-lg bg-brand-blue-light p-3 text-sm"
                                >
                                    <Checkbox
                                        id="custody-confirm"
                                        checked={form.data.confirmed}
                                        disabled={form.processing}
                                        onCheckedChange={(checked) =>
                                            form.setData(
                                                'confirmed',
                                                checked === true,
                                            )
                                        }
                                    />
                                    I confirm that only these NETs are being
                                    offered. The Driver must independently
                                    verify receipt.
                                </label>
                                {Object.entries(form.errors).map(
                                    ([key, message]) => (
                                        <p
                                            key={key}
                                            role="alert"
                                            className="text-sm text-brand-red"
                                        >
                                            {message}
                                        </p>
                                    ),
                                )}
                            </div>
                            <div className="flex shrink-0 justify-end gap-3 border-t border-ash-100 p-5">
                                <Button
                                    type="button"
                                    variant="outline"
                                    disabled={form.processing}
                                    onClick={close}
                                >
                                    Cancel
                                </Button>
                                <Button
                                    type="submit"
                                    disabled={
                                        form.processing ||
                                        !form.data.confirmed ||
                                        !form.data.item_ids.length
                                    }
                                >
                                    {form.processing
                                        ? 'Recording…'
                                        : 'Record NET offer'}
                                </Button>
                            </div>
                        </form>
                    )}
                </DialogContent>
            </Dialog>
            <Dialog
                open={opened && historyMode}
                onOpenChange={(value) => {
                    if (!value) close();
                }}
            >
                <DialogContent className="application-shell flex max-h-[90dvh] flex-col overflow-hidden rounded-2xl border-ash-200 bg-white p-0 text-brand-blue shadow-xl sm:max-w-2xl [&>button]:text-ash-500">
                    <DialogHeader className="shrink-0 border-b border-ash-100 p-5 pr-12">
                        <DialogTitle>
                            Custody History
                            {detail ? ` · ${detail.stock.worker_name}` : ''}
                        </DialogTitle>
                        <DialogDescription className="text-ash-600">
                            NET offers and independent receipt confirmations.
                            Times shown in Asia/Colombo.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="min-h-0 overflow-y-auto p-5">
                        {failure ? (
                            <p role="alert" className="text-sm text-brand-red">
                                {failure}
                            </p>
                        ) : !detail ? (
                            <p role="status" className="text-sm text-ash-600">
                                Loading history...
                            </p>
                        ) : (
                            <CustodyReceiptHistory receipts={detail.history} />
                        )}
                    </div>
                </DialogContent>
            </Dialog>
        </>
    );
}

function Empty({ children }: { children: string }) {
    return (
        <div className="rounded-2xl border border-ash-200 bg-white p-8 text-center text-sm text-ash-600">
            <ArrowRightLeft className="mx-auto mb-3 size-7 text-ash-400" />
            {children}
        </div>
    );
}
