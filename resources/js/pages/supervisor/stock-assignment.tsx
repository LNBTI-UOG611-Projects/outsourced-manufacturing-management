import DirectoryPage from '@/components/application/directory-page';
import { Head, router, useForm } from '@inertiajs/react';
import { useEffect, useRef, useState, type FormEvent } from 'react';
import { ArrowRight, CalendarDays, Pencil } from 'lucide-react';
import StockAssignmentController from '@/actions/App/Http/Controllers/Supervisor/StockAssignmentController';
import WeeklyStocksPlanner from '@/components/application/weekly-stocks-planner';
import SearchOptions from '@/components/accounts/search-options';
import AccountSearchInput from '@/components/accounts/account-search-input';
import AccountPanel from '@/components/accounts/account-panel';
import { AccountFilterChip } from '@/components/accounts/account-filter-chips';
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
import { inclusiveDeliveryWeek } from '@/lib/driver-handovers';

type Net = {
    net_type_id: string;
    type_name: string;
    weekly_capacity: number;
    remaining: number;
};
type Worker = {
    user_id: string;
    name: string;
    employee_code: string;
    nets: Net[];
    stock_id: string | null;
};
type Version = {
    outside_worker_id: string;
    net_type_id: string | null;
    week_start_date: string;
    planned_quantity: number;
};
type Stock = Version & {
    stock_id: string;
    worker_name: string;
    type_name: string | null;
    week_end: string;
    status: string;
    item_count: number;
};
type DeliveryWeek = { start: string; end: string };
type WeekView = 'current' | 'upcoming' | 'previous' | 'all';
type Props = {
    stocks: {
        data: Stock[];
        total: number;
        current_page: number;
        last_page: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    workers: Worker[];
    period: DeliveryWeek | null;
    weeks: {
        current: DeliveryWeek | null;
        upcoming: DeliveryWeek | null;
        previous: DeliveryWeek[];
    };
    viewingPeriod: DeliveryWeek | null;
    hasZone: boolean;
    canPlan: boolean;
    statusCounts: {
        all: number;
        planned: number;
        assigned: number;
        in_progress: number;
        cancelled: number;
    };
    filters: {
        search: string;
        state: string;
        week: WeekView;
        week_start: string;
    };
    maxQuantity: number;
};
type Editor = { mode: 'plan' | 'edit' | 'cancel'; stock?: Stock };
const formatDate = (date: string) => date.split('-').reverse().join('/');
const version = (stock: Stock): Version => ({
    outside_worker_id: stock.outside_worker_id,
    net_type_id: stock.net_type_id,
    week_start_date: stock.week_start_date,
    planned_quantity: stock.planned_quantity,
});

export default function StockAssignment({
    stocks,
    workers,
    period: planningPeriod,
    weeks: deliveryWeeks,
    viewingPeriod: selectedPeriod,
    hasZone,
    canPlan,
    statusCounts,
    filters,
    maxQuantity,
}: Props) {
    const period = planningPeriod
        ? inclusiveDeliveryWeek(planningPeriod)
        : null;
    const weeks = {
        current: deliveryWeeks.current
            ? inclusiveDeliveryWeek(deliveryWeeks.current)
            : null,
        upcoming: deliveryWeeks.upcoming
            ? inclusiveDeliveryWeek(deliveryWeeks.upcoming)
            : null,
        previous: deliveryWeeks.previous.map(inclusiveDeliveryWeek),
    };
    const viewingPeriod = selectedPeriod
        ? inclusiveDeliveryWeek(selectedPeriod)
        : null;
    const [editor, setEditor] = useState<Editor | null>(null);
    const [weeklyStocksOpen, setWeeklyStocksOpen] = useState(false);
    const [selectedStockIds, setSelectedStockIds] = useState<string[]>([]);
    const [bulkConfirmationOpen, setBulkConfirmationOpen] = useState(false);
    const [bulkProcessing, setBulkProcessing] = useState(false);
    const [bulkResult, setBulkResult] = useState('');
    const submitting = useRef(false);
    const stepTitle = useRef<HTMLHeadingElement>(null);
    useEffect(() => {
        if (editor?.mode === 'edit') {
            stepTitle.current?.focus({ preventScroll: true });
        }
    }, [editor?.mode]);
    const [netStock, setNetStock] = useState<Stock | null>(null);
    const [netRows, setNetRows] = useState<
        | {
              item_id: string;
              unique_net_no: string;
              type_name: string;
              status: string;
          }[]
        | null
    >(null);
    const [netError, setNetError] = useState('');
    useEffect(() => {
        if (!netStock) return;
        const controller = new AbortController();
        fetch(StockAssignmentController.nets.url(netStock.stock_id), {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
            signal: controller.signal,
        })
            .then(async (response) => {
                if (
                    !response.ok ||
                    !response.headers
                        .get('content-type')
                        ?.includes('application/json')
                )
                    throw new Error(
                        'Unable to load NETs. Refresh and try again.',
                    );
                const data = await response.json();
                if (!controller.signal.aborted) setNetRows(data.nets);
            })
            .catch(() => {
                if (!controller.signal.aborted)
                    setNetError('Unable to load NETs. Refresh and try again.');
            });
        return () => controller.abort();
    }, [netStock]);
    const [search, setSearch] = useState(filters.search);
    const [state, setState] = useState(filters.state);
    const [week, setWeek] = useState<WeekView>(filters.week);
    const [historicalWeek, setHistoricalWeek] = useState(filters.week_start);
    const form = useForm({
        outside_worker_id: '',
        net_type_id: '',
        planned_quantity: '',
        expected_week_start_date: '',
        expected: null as Version | null,
    });
    const eligibleStocks = stocks.data.filter(
        (stock) => stock.status === 'planned' && stock.item_count === 0,
    );
    const selectedStocks = eligibleStocks.filter((stock) =>
        selectedStockIds.includes(stock.stock_id),
    );
    useEffect(() => {
        setSelectedStockIds([]);
    }, [
        stocks.data,
        filters.search,
        filters.state,
        filters.week,
        filters.week_start,
    ]);
    async function cancelSelectedStocks() {
        if (bulkProcessing || selectedStocks.length === 0) return;
        setBulkProcessing(true);
        setBulkResult('');
        setBulkConfirmationOpen(false);
        let cancelled = 0;
        const failed: string[] = [];
        for (const stock of selectedStocks) {
            const succeeded = await new Promise<boolean>((resolve) => {
                router.post(
                    StockAssignmentController.cancel.url(stock.stock_id),
                    { expected: version(stock), confirmed: true },
                    {
                        preserveScroll: true,
                        preserveState: true,
                        onSuccess: () => resolve(true),
                        onError: () => resolve(false),
                        onCancel: () => resolve(false),
                        onFinish: () => resolve(false),
                    },
                );
            });
            if (succeeded) cancelled++;
            else failed.push(stock.worker_name);
        }
        setSelectedStockIds([]);
        setBulkProcessing(false);
        setBulkResult(
            failed.length === 0
                ? `${cancelled} stock${cancelled === 1 ? '' : 's'} cancelled.`
                : `${cancelled} cancelled; ${failed.length} could not be cancelled (${failed.join(', ')}). Refresh and review these stocks.`,
        );
        router.reload();
    }
    useEffect(() => {
        setSearch(filters.search);
        setState(filters.state);
        setWeek(filters.week);
        setHistoricalWeek(filters.week_start);
    }, [filters.search, filters.state, filters.week, filters.week_start]);
    const selectedWorker = workers.find(
        (worker) => worker.user_id === form.data.outside_worker_id,
    );
    const selectedNet = selectedWorker?.nets.find(
        (net) => net.net_type_id === form.data.net_type_id,
    );
    const previous = editor?.mode === 'edit' ? editor.stock : undefined;
    const credit =
        previous &&
        previous.outside_worker_id === selectedWorker?.user_id &&
        previous.net_type_id === selectedNet?.net_type_id &&
        previous.week_start_date === period?.start
            ? previous.planned_quantity
            : 0;
    const remaining = selectedNet
        ? Math.min(
              maxQuantity,
              previous?.net_type_id === null
                  ? selectedNet.weekly_capacity
                  : selectedNet.remaining + credit,
          )
        : 0;
    function open(mode: Editor['mode'], stock?: Stock) {
        form.reset();
        form.clearErrors();
        form.setData({
            outside_worker_id: stock?.outside_worker_id ?? '',
            net_type_id: stock?.net_type_id ?? '',
            planned_quantity: stock ? String(stock.planned_quantity) : '',
            expected_week_start_date:
                stock?.week_start_date ?? period?.start ?? '',
            expected: stock ? version(stock) : null,
        });
        setEditor({ mode, stock });
    }
    const savedUnchanged = Boolean(
        editor?.stock &&
        form.data.outside_worker_id === editor.stock.outside_worker_id &&
        form.data.net_type_id === editor.stock.net_type_id &&
        Number(form.data.planned_quantity) === editor.stock.planned_quantity &&
        form.data.expected_week_start_date === editor.stock.week_start_date,
    );
    function submit(event: FormEvent) {
        event.preventDefault();
        if (!editor || form.processing || submitting.current) return;
        if (
            (editor.mode === 'plan' || editor.mode === 'edit') &&
            savedUnchanged
        ) {
            form.clearErrors();
            setEditor(null);
            return;
        }
        submitting.current = true;
        const options = {
            preserveScroll: true,
            preserveState: true,
            onFinish: () => {
                submitting.current = false;
            },
            onSuccess: () => setEditor(null),
        };
        if (editor.mode === 'cancel') {
            if (!editor.stock) {
                submitting.current = false;
                return;
            }
            form.transform((data) => ({
                expected: data.expected,
                confirmed: true,
            }));
            form.post(
                StockAssignmentController.cancel.url(editor.stock.stock_id),
                options,
            );
        } else if (editor.stock) {
            form.transform((data) => ({ ...data }));
            form.patch(
                StockAssignmentController.update.url(editor.stock.stock_id),
                options,
            );
        } else {
            form.transform(({ expected: _expected, ...data }) => data);
            form.post(StockAssignmentController.store.url(), options);
        }
    }
    function filter(event?: FormEvent) {
        event?.preventDefault();
        router.get(
            StockAssignmentController.index.url(),
            {
                search,
                state,
                week,
                ...(week === 'previous' && historicalWeek
                    ? { week_start: historicalWeek }
                    : {}),
            },
            { preserveState: true, replace: true },
        );
    }
    function selectState(next: string) {
        setState(next);
        router.get(
            StockAssignmentController.index.url(),
            {
                search,
                state: next,
                week,
                ...(week === 'previous' && historicalWeek
                    ? { week_start: historicalWeek }
                    : {}),
            },
            { preserveState: true, replace: true },
        );
    }
    function clearSearch() {
        setSearch('');
        router.get(
            StockAssignmentController.index.url(),
            {
                state,
                week,
                ...(week === 'previous' && historicalWeek
                    ? { week_start: historicalWeek }
                    : {}),
            },
            { preserveState: true, replace: true },
        );
    }
    function selectWeek(view: WeekView, start?: string) {
        const history =
            view === 'previous'
                ? (start ?? (historicalWeek || weeks.previous[0]?.start || ''))
                : '';
        setWeek(view);
        setHistoricalWeek(history);
        router.get(
            StockAssignmentController.index.url(),
            {
                search,
                state,
                week: view,
                ...(history ? { week_start: history } : {}),
            },
            { preserveState: true, replace: true },
        );
    }
    const planning = editor?.mode === 'plan' || editor?.mode === 'edit';
    const deliveryWeek = editor?.stock
        ? { start: editor.stock.week_start_date, end: editor.stock.week_end }
        : period;
    return (
        <>
            <Head title="Weekly Stocks" />
            <DirectoryPage>
                <header className="flex flex-col gap-4 text-brand-blue">
                    <div>
                        <h1 className="text-2xl font-semibold sm:text-3xl">
                            Weekly Stocks
                        </h1>
                    </div>
                    <Button
                        disabled={!canPlan}
                        onClick={() => setWeeklyStocksOpen(true)}
                        className="supervisor-planning-cta flex h-auto min-h-11 w-full items-center justify-start gap-3 rounded-md bg-green-700 px-4 py-2.5 text-sm font-semibold text-white shadow-sm transition-colors hover:bg-green-800 focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-green-700 dark:hover:bg-green-800"
                    >
                        <CalendarDays
                            aria-hidden="true"
                            className="size-5 shrink-0"
                        />
                        <span className="flex-1 text-left whitespace-normal">
                            Plan Upcoming Week Stocks
                        </span>
                        <ArrowRight
                            aria-hidden="true"
                            className="size-4 shrink-0"
                        />
                    </Button>
                </header>
                {!hasZone ? (
                    <p className="rounded-xl border border-ash-200 bg-white p-6 text-sm text-ash-600">
                        You do not currently have an assigned zone.
                    </p>
                ) : (
                    <>
                        {!canPlan && (
                            <p className="text-sm text-brand-red">
                                Your zone assignment must cover the upcoming
                                delivery week before planning.
                            </p>
                        )}
                        <div
                            role="group"
                            aria-label="Filter stocks by status"
                            className="flex flex-wrap gap-2 xl:flex-nowrap"
                        >
                            {[
                                {
                                    value: '',
                                    label: 'All stocks',
                                    count: statusCounts.all,
                                },
                                {
                                    value: 'planned',
                                    label: 'Planned',
                                    count: statusCounts.planned,
                                },
                                {
                                    value: 'assigned',
                                    label: 'Assigned',
                                    count: statusCounts.assigned,
                                },
                                {
                                    value: 'in_progress',
                                    label: 'In Progress',
                                    count: statusCounts.in_progress,
                                },
                                {
                                    value: 'cancelled',
                                    label: 'Cancelled',
                                    count: statusCounts.cancelled,
                                },
                            ].map((status) => (
                                <AccountFilterChip
                                    key={status.value || 'all'}
                                    label={status.label}
                                    count={status.count}
                                    selected={state === status.value}
                                    disabled={false}
                                    onClick={() => selectState(status.value)}
                                    className="flex-1 justify-center whitespace-nowrap"
                                />
                            ))}
                        </div>
                        <form
                            onSubmit={filter}
                            className="flex flex-wrap items-center gap-2 rounded-2xl border border-ash-200 bg-white p-4"
                        >
                            <div className="w-full space-y-2 border-b border-ash-100 pb-2">
                                <div
                                    role="group"
                                    aria-label="Delivery week"
                                    className="grid grid-cols-2 gap-2 md:grid-cols-[1fr_1fr_1fr_0.7fr]"
                                >
                                    {(
                                        [
                                            ['previous', 'Previous Weeks'],
                                            ['current', 'Current Week'],
                                            ['upcoming', 'Upcoming Week'],
                                            ['all', 'All Weeks'],
                                        ] as const
                                    ).map(([value, label]) => {
                                        const dates =
                                            value === 'current'
                                                ? weeks.current
                                                : value === 'upcoming'
                                                  ? weeks.upcoming
                                                  : value === 'previous'
                                                    ? (weeks.previous.find(
                                                          (entry) =>
                                                              entry.start ===
                                                              historicalWeek,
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
                                                className="h-auto min-h-12 min-w-0 flex-col gap-0.5 px-3 py-2 text-sm"
                                                aria-pressed={week === value}
                                                onClick={() =>
                                                    selectWeek(value)
                                                }
                                            >
                                                <span>{label}</span>
                                                <span className="text-xs font-normal tabular-nums opacity-80">
                                                    {dates ? (
                                                        <>
                                                            {formatDate(
                                                                dates.start,
                                                            )}{' '}
                                                            &ndash;{' '}
                                                            {formatDate(
                                                                dates.end,
                                                            )}
                                                        </>
                                                    ) : value === 'all' ? (
                                                        'Every week'
                                                    ) : (
                                                        'No previous weeks'
                                                    )}
                                                </span>
                                            </Button>
                                        );
                                    })}
                                </div>
                                {week === 'previous' && (
                                    <div className="max-w-sm space-y-1">
                                        <Label htmlFor="stock-history-week">
                                            Previous delivery week
                                        </Label>
                                        <SearchOptions
                                            id="stock-history-week"
                                            value={historicalWeek}
                                            floating
                                            onChange={(value) =>
                                                selectWeek('previous', value)
                                            }
                                            placeholder={
                                                weeks.previous.length
                                                    ? 'Select week'
                                                    : 'No previous weeks'
                                            }
                                            options={weeks.previous.map(
                                                (entry) => ({
                                                    value: entry.start,
                                                    label: `${formatDate(entry.start)} - ${formatDate(entry.end)}`,
                                                }),
                                            )}
                                        />
                                    </div>
                                )}
                                <p aria-live="polite" className="sr-only">
                                    {viewingPeriod ? (
                                        <>
                                            <span className="font-medium text-brand-blue">
                                                {formatDate(
                                                    viewingPeriod.start,
                                                )}
                                            </span>{' '}
                                            &mdash;{' '}
                                            <span className="font-medium text-brand-blue">
                                                {formatDate(viewingPeriod.end)}
                                            </span>
                                        </>
                                    ) : week === 'all' ? (
                                        'All delivery weeks'
                                    ) : (
                                        'No previous delivery weeks available.'
                                    )}
                                </p>
                            </div>
                            <div className="flex w-full min-w-0 flex-wrap items-center gap-2 sm:flex-nowrap">
                                <Label
                                    htmlFor="stock-search"
                                    className="shrink-0"
                                >
                                    Search Worker or Net Type
                                </Label>
                                <div className="min-w-48 flex-1">
                                    <AccountSearchInput
                                        id="stock-search"
                                        value={search}
                                        appliedValue={filters.search}
                                        loading={false}
                                        onChange={setSearch}
                                        onClear={clearSearch}
                                        placeholder="Search Worker or NET type"
                                    />
                                </div>
                            </div>
                        </form>
                        {eligibleStocks.length > 0 && (
                            <div
                                className="flex flex-wrap items-center gap-3 rounded-xl border border-ash-200 bg-brand-blue-light p-3 text-sm"
                                role="region"
                                aria-label="Selected stock actions"
                            >
                                <Checkbox
                                    aria-label="Select all eligible stocks on this page"
                                    checked={
                                        selectedStocks.length ===
                                        eligibleStocks.length
                                            ? true
                                            : selectedStocks.length > 0
                                              ? 'indeterminate'
                                              : false
                                    }
                                    disabled={bulkProcessing}
                                    onCheckedChange={(checked) =>
                                        setSelectedStockIds(
                                            checked === true
                                                ? eligibleStocks.map(
                                                      (stock) => stock.stock_id,
                                                  )
                                                : [],
                                        )
                                    }
                                />
                                <span>
                                    {selectedStocks.length > 0
                                        ? `${selectedStocks.length} selected`
                                        : 'Select all eligible stocks on this page'}
                                </span>
                                {selectedStocks.length > 0 && (
                                    <Button
                                        type="button"
                                        variant="destructive"
                                        size="sm"
                                        className="ml-auto"
                                        disabled={bulkProcessing}
                                        onClick={() =>
                                            setBulkConfirmationOpen(true)
                                        }
                                    >
                                        Cancel Selected ({selectedStocks.length}
                                        )
                                    </Button>
                                )}
                            </div>
                        )}
                        {bulkResult && (
                            <p
                                role="status"
                                className="text-sm text-brand-blue"
                            >
                                {bulkResult}
                            </p>
                        )}
                        <section
                            aria-label="Stocks"
                            className="application-results grid grid-cols-1 content-start items-stretch gap-4 px-1 pb-2 md:grid-cols-2 xl:group-data-[sidebar=closed]/application:grid-cols-4 xl:group-data-[sidebar=open]/application:grid-cols-3"
                        >
                            {stocks.data.map((stock) => {
                                const fixed =
                                    stock.item_count > 0 ||
                                    [
                                        'nets_assigned',
                                        'in_progress',
                                        'completed',
                                    ].includes(stock.status);
                                const draft =
                                    !fixed && stock.status === 'planned';
                                return (
                                    <article
                                        key={stock.stock_id}
                                        className="flex h-full min-w-0 flex-col gap-3 rounded-xl border border-ash-200 bg-white p-4"
                                    >
                                        <header className="flex items-start gap-3">
                                            {draft && (
                                                <Checkbox
                                                    aria-label={`Select ${stock.worker_name} stock`}
                                                    checked={selectedStockIds.includes(
                                                        stock.stock_id,
                                                    )}
                                                    disabled={bulkProcessing}
                                                    onCheckedChange={(
                                                        checked,
                                                    ) =>
                                                        setSelectedStockIds(
                                                            (current) =>
                                                                checked === true
                                                                    ? [
                                                                          ...current,
                                                                          stock.stock_id,
                                                                      ]
                                                                    : current.filter(
                                                                          (
                                                                              id,
                                                                          ) =>
                                                                              id !==
                                                                              stock.stock_id,
                                                                      ),
                                                        )
                                                    }
                                                />
                                            )}
                                            <div className="min-w-0 flex-1">
                                                <h2 className="font-semibold break-words text-brand-blue">
                                                    {stock.worker_name}
                                                </h2>
                                                <p className="text-sm text-ash-500">
                                                    {
                                                        workers.find(
                                                            (worker) =>
                                                                worker.user_id ===
                                                                stock.outside_worker_id,
                                                        )?.employee_code
                                                    }
                                                </p>
                                            </div>
                                            <span
                                                className={
                                                    'w-fit rounded-md px-2 py-1 text-xs font-medium ' +
                                                    (stock.status ===
                                                    'cancelled'
                                                        ? 'bg-brand-red-light text-brand-red'
                                                        : fixed
                                                          ? 'bg-green-50 text-green-700'
                                                          : 'bg-brand-blue-light text-brand-blue')
                                                }
                                            >
                                                {stock.status === 'cancelled'
                                                    ? 'Cancelled'
                                                    : fixed
                                                      ? ({
                                                            nets_assigned:
                                                                'Nets Assigned',
                                                            in_progress:
                                                                'In Progress',
                                                            completed:
                                                                'Completed',
                                                        }[stock.status] ??
                                                        'Nets Assigned')
                                                      : 'Planned'}
                                            </span>
                                        </header>
                                        <dl className="grid grid-cols-2 gap-x-3 gap-y-2 text-sm">
                                            <div>
                                                <dt className="text-xs text-ash-500">
                                                    Net Type
                                                </dt>
                                                <dd className="font-medium text-brand-blue">
                                                    {stock.type_name ??
                                                        'Legacy stock - select a Net Type'}
                                                </dd>
                                            </div>
                                            <div>
                                                <dt className="text-xs text-ash-500">
                                                    Quantity
                                                </dt>
                                                <dd>
                                                    {stock.planned_quantity.toLocaleString()}
                                                    {fixed &&
                                                        ` (${stock.item_count} Nets assigned)`}
                                                </dd>
                                            </div>
                                        </dl>
                                        <p className="flex items-center gap-2 text-sm text-ash-600">
                                            <CalendarDays
                                                aria-hidden="true"
                                                className="size-4 shrink-0"
                                            />
                                            {formatDate(stock.week_start_date)}{' '}
                                            – {formatDate(stock.week_end)}
                                        </p>
                                        <div className="mt-auto border-t border-ash-100 pt-3">
                                            {draft && (
                                                <Button
                                                    className="w-full bg-brand-blue text-white hover:bg-brand-blue-hover"
                                                    disabled={
                                                        !canPlan ||
                                                        period?.start !==
                                                            stock.week_start_date
                                                    }
                                                    onClick={() =>
                                                        open('edit', stock)
                                                    }
                                                >
                                                    <Pencil
                                                        aria-hidden="true"
                                                        className="size-4"
                                                    />{' '}
                                                    Edit
                                                </Button>
                                            )}
                                        </div>
                                    </article>
                                );
                            })}
                        </section>
                        {stocks.data.length === 0 && (
                            <p className="py-10 text-center text-sm text-ash-500">
                                No stocks match these filters for verified
                                Workers in your zone.
                            </p>
                        )}
                        <nav
                            aria-label="Stock pagination"
                            className="flex flex-wrap items-center justify-between gap-3 text-sm text-ash-500"
                        >
                            <p>
                                {stocks.total} stocks &middot; Page{' '}
                                {stocks.current_page} of {stocks.last_page}
                            </p>
                            <div className="flex gap-2">
                                <Button
                                    variant="outline"
                                    disabled={!stocks.prev_page_url}
                                    onClick={() =>
                                        stocks.prev_page_url &&
                                        router.get(stocks.prev_page_url)
                                    }
                                >
                                    Previous
                                </Button>
                                <Button
                                    variant="outline"
                                    disabled={!stocks.next_page_url}
                                    onClick={() =>
                                        stocks.next_page_url &&
                                        router.get(stocks.next_page_url)
                                    }
                                >
                                    Next
                                </Button>
                            </div>
                        </nav>
                    </>
                )}
            </DirectoryPage>
            <Dialog
                open={bulkConfirmationOpen}
                onOpenChange={(open) =>
                    !bulkProcessing && setBulkConfirmationOpen(open)
                }
            >
                <DialogContent className="rounded-2xl border border-ash-200 bg-white text-soft-black sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle className="text-brand-blue">
                            Cancel selected stocks?
                        </DialogTitle>
                        <DialogDescription>
                            Cancel {selectedStocks.length} planned stock
                            {selectedStocks.length === 1 ? '' : 's'}? Each stock
                            will be checked against the current lifecycle rules.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="flex justify-end gap-2">
                        <Button
                            type="button"
                            variant="secondary"
                            onClick={() => setBulkConfirmationOpen(false)}
                        >
                            Keep stocks
                        </Button>
                        <Button
                            type="button"
                            variant="destructive"
                            disabled={
                                bulkProcessing || selectedStocks.length === 0
                            }
                            onClick={() => void cancelSelectedStocks()}
                        >
                            Confirm cancellation
                        </Button>
                    </div>
                </DialogContent>
            </Dialog>
            <WeeklyStocksPlanner
                open={weeklyStocksOpen}
                onClose={() => setWeeklyStocksOpen(false)}
                onSaved={() => {
                    setWeeklyStocksOpen(false);
                    router.reload();
                }}
            />
            <AccountPanel
                open={editor?.mode === 'edit'}
                onOpenChange={(open) => {
                    if (!open && !form.processing && !submitting.current)
                        setEditor(null);
                }}
                title="Edit Weekly Stock"
                description="Edit the qualified NET type and planned quantity."
                formId="weekly-stock-edit"
                onSubmit={submit}
                footer={
                    <>
                        <Button
                            type="button"
                            variant="secondary"
                            disabled={form.processing}
                            onClick={() => setEditor(null)}
                        >
                            Cancel
                        </Button>
                        <Button
                            type="submit"
                            form="weekly-stock-edit"
                            disabled={
                                form.processing ||
                                (!savedUnchanged &&
                                    (!selectedNet ||
                                        remaining < 1 ||
                                        Number(form.data.planned_quantity) <
                                            1 ||
                                        Number(form.data.planned_quantity) >
                                            remaining))
                            }
                        >
                            {form.processing ? 'Saving...' : 'Save Changes'}
                        </Button>
                    </>
                }
            >
                {editor?.mode === 'edit' && editor.stock && (
                    <>
                        <div className="rounded-xl bg-brand-blue-light p-3 text-sm text-brand-blue">
                            <p className="font-semibold">
                                {editor.stock.worker_name}
                            </p>
                            <p>
                                {selectedWorker?.employee_code ??
                                    'Worker code unavailable'}
                            </p>
                            <p className="mt-2 flex items-center gap-2">
                                <CalendarDays
                                    aria-hidden="true"
                                    className="size-4"
                                />
                                {formatDate(editor.stock.week_start_date)} –{' '}
                                {formatDate(editor.stock.week_end)}
                            </p>
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="edit-stock-net-type">
                                Qualified NET Type
                            </Label>
                            <SearchOptions
                                id="edit-stock-net-type"
                                value={form.data.net_type_id}
                                onChange={(value) =>
                                    form.setData('net_type_id', value)
                                }
                                placeholder="Select NET Type"
                                options={(selectedWorker?.nets ?? []).map(
                                    (net) => ({
                                        value: net.net_type_id,
                                        label: net.type_name,
                                    }),
                                )}
                            />
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="edit-stock-quantity">
                                Planned Quantity
                            </Label>
                            <Input
                                id="edit-stock-quantity"
                                type="number"
                                min={1}
                                max={remaining || 1}
                                step={1}
                                required
                                value={form.data.planned_quantity}
                                onChange={(event) =>
                                    form.setData(
                                        'planned_quantity',
                                        event.target.value,
                                    )
                                }
                            />
                            {selectedNet && (
                                <p className="text-xs text-ash-600">
                                    Maximum {remaining.toLocaleString()} NETs
                                    for this week.
                                </p>
                            )}
                        </div>
                        {Object.entries(form.errors).map(([field, error]) => (
                            <p
                                key={field}
                                role="alert"
                                className="text-sm text-brand-red"
                            >
                                {error}
                            </p>
                        ))}
                    </>
                )}
            </AccountPanel>
            <Dialog
                open={netStock !== null}
                onOpenChange={(open) => {
                    if (!open) setNetStock(null);
                }}
            >
                <DialogContent className="flex max-h-[85dvh] flex-col overflow-hidden rounded-2xl border border-ash-200 bg-white p-6 text-soft-black shadow-xl sm:max-w-lg [&>button]:text-ash-500">
                    <DialogHeader>
                        <DialogTitle className="text-brand-blue">
                            Assigned NETs
                        </DialogTitle>
                        <DialogDescription className="text-ash-600">
                            {netStock?.worker_name}
                        </DialogDescription>
                    </DialogHeader>
                    <div
                        className="application-nav-scroll min-h-0 overflow-y-auto pr-2"
                        aria-live="polite"
                    >
                        {netError ? (
                            <p className="text-sm text-brand-red">{netError}</p>
                        ) : netRows === null ? (
                            <p className="text-sm text-ash-500">
                                Loading NETs...
                            </p>
                        ) : netRows.length === 0 ? (
                            <p className="text-sm text-ash-500">
                                No NETs assigned.
                            </p>
                        ) : (
                            <ul className="divide-y divide-ash-100">
                                {netRows.map((net) => (
                                    <li
                                        key={net.item_id}
                                        className="flex flex-wrap items-center justify-between gap-2 py-3 text-sm"
                                    >
                                        <div>
                                            <p className="font-medium text-brand-blue">
                                                {net.unique_net_no}
                                            </p>
                                            <p className="text-xs text-ash-500">
                                                {net.type_name}
                                            </p>
                                        </div>
                                        <span className="rounded-md bg-brand-blue-light px-2 py-1 text-xs text-brand-blue">
                                            {net.status.replaceAll('_', ' ')}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </div>
                </DialogContent>
            </Dialog>
            <Dialog
                open={editor !== null && editor.mode !== 'edit'}
                onOpenChange={(open) => {
                    if (!open && !form.processing && !submitting.current)
                        setEditor(null);
                }}
            >
                <DialogContent className="application-shell max-h-[90dvh] grid-rows-[auto_minmax(0,1fr)] overflow-hidden rounded-2xl border border-ash-200 bg-white p-6 text-soft-black shadow-xl sm:max-w-lg [&_input]:bg-white [&_input]:text-soft-black [&_label]:text-soft-black [&>button]:text-ash-500">
                    <DialogHeader>
                        <DialogTitle
                            ref={stepTitle}
                            tabIndex={-1}
                            className="pr-8 text-xl text-brand-blue outline-none"
                        >
                            {editor?.mode === 'cancel'
                                ? 'Cancel stock'
                                : editor?.mode === 'edit'
                                  ? 'Edit Stock Plan'
                                  : 'Plan Stock'}
                        </DialogTitle>
                        <DialogDescription
                            className={planning ? 'sr-only' : 'text-ash-600'}
                        >
                            {planning
                                ? 'Stock plan details'
                                : editor?.stock?.worker_name}
                        </DialogDescription>
                    </DialogHeader>
                    <form
                        onSubmit={submit}
                        className="application-nav-scroll min-h-0 space-y-4 overflow-y-auto px-1 py-1 motion-safe:animate-in motion-safe:duration-200 motion-safe:fade-in motion-safe:slide-in-from-right-1"
                    >
                        {planning ? (
                            <fieldset
                                disabled={form.processing}
                                className="min-w-0 space-y-4"
                            >
                                <div className="space-y-1">
                                    <Label htmlFor="stock-worker">
                                        Outside Worker
                                    </Label>
                                    <SearchOptions
                                        id="stock-worker"
                                        value={form.data.outside_worker_id}
                                        onChange={(value) => {
                                            form.setData(
                                                'outside_worker_id',
                                                value,
                                            );
                                            form.setData('net_type_id', '');
                                        }}
                                        placeholder="Select Worker"
                                        options={workers
                                            .filter(
                                                (worker) =>
                                                    worker.stock_id === null ||
                                                    worker.stock_id ===
                                                        previous?.stock_id,
                                            )
                                            .map((worker) => ({
                                                value: worker.user_id,
                                                label: `${worker.name} - ${worker.employee_code}`,
                                            }))}
                                    />
                                </div>
                                <div className="space-y-1">
                                    <Label htmlFor="stock-net-type">
                                        Qualified Net Type
                                    </Label>
                                    <SearchOptions
                                        id="stock-net-type"
                                        value={form.data.net_type_id}
                                        onChange={(value) =>
                                            form.setData('net_type_id', value)
                                        }
                                        placeholder="Select Net Type"
                                        options={(
                                            selectedWorker?.nets ?? []
                                        ).map((net) => ({
                                            value: net.net_type_id,
                                            label: net.type_name,
                                        }))}
                                    />
                                </div>
                                <div className="space-y-1">
                                    <Label htmlFor="stock-quantity">
                                        Quantity
                                    </Label>
                                    <Input
                                        id="stock-quantity"
                                        type="number"
                                        min={1}
                                        max={remaining || 1}
                                        step={1}
                                        required
                                        disabled={form.processing}
                                        value={form.data.planned_quantity}
                                        onChange={(event) =>
                                            form.setData(
                                                'planned_quantity',
                                                event.target.value,
                                            )
                                        }
                                    />
                                    {selectedNet && (
                                        <p className="text-xs text-ash-500">
                                            Up to {remaining.toLocaleString()}{' '}
                                            Nets for this plan.
                                        </p>
                                    )}
                                </div>
                                {deliveryWeek && (
                                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                        <div className="space-y-1">
                                            <Label htmlFor="stock-week-start">
                                                Week Start
                                            </Label>
                                            <Input
                                                id="stock-week-start"
                                                type="date"
                                                value={deliveryWeek.start}
                                                readOnly
                                                className="bg-ash-50 text-brand-blue"
                                            />
                                        </div>
                                        <div className="space-y-1">
                                            <Label htmlFor="stock-week-end">
                                                Week End
                                            </Label>
                                            <Input
                                                id="stock-week-end"
                                                type="date"
                                                value={deliveryWeek.end}
                                                readOnly
                                                className="bg-ash-50 text-brand-blue"
                                            />
                                        </div>
                                    </div>
                                )}
                            </fieldset>
                        ) : (
                            <p className="text-sm">
                                Cancel this unassigned stock plan?
                            </p>
                        )}
                        {Object.entries(form.errors).map(([field, error]) => (
                            <p
                                key={field}
                                role="alert"
                                className="text-sm text-brand-red"
                            >
                                {error}
                            </p>
                        ))}
                        <div className="flex flex-wrap items-center justify-end gap-2 border-t border-ash-100 pt-4">
                            <Button
                                type="button"
                                variant="outline"
                                disabled={form.processing}
                                onClick={() => {
                                    if (submitting.current) return;
                                    form.clearErrors();
                                    setEditor(null);
                                }}
                            >
                                Cancel
                            </Button>
                            {planning && (
                                <Button
                                    type="submit"
                                    variant="outline"
                                    disabled={
                                        form.processing ||
                                        (!savedUnchanged &&
                                            (!selectedNet || remaining < 1))
                                    }
                                >
                                    {form.processing
                                        ? 'Saving...'
                                        : 'Save Plan'}
                                </Button>
                            )}
                            <Button
                                type="submit"
                                disabled={
                                    form.processing ||
                                    (planning &&
                                        !savedUnchanged &&
                                        (!selectedNet || remaining < 1))
                                }
                            >
                                {form.processing
                                    ? 'Saving...'
                                    : planning
                                      ? 'Save Plan'
                                      : 'Confirm cancellation'}
                            </Button>
                        </div>
                    </form>
                </DialogContent>
            </Dialog>
        </>
    );
}
