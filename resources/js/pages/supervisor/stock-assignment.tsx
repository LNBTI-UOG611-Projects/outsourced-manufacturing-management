import { Head, router, useForm } from '@inertiajs/react';
import { useEffect, useRef, useState, type FormEvent } from 'react';
import {
    ArrowRight,
    ChevronLeft,
    ChevronRight,
    Expand,
    PackageCheck,
    Pencil,
    Plus,
    Search,
} from 'lucide-react';
import StockAssignmentController from '@/actions/App/Http/Controllers/Supervisor/StockAssignmentController';
import SearchOptions from '@/components/accounts/search-options';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import type { Page } from '@inertiajs/core';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { photo } from '@/routes/supervisor/zone-staff';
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
    filters: {
        search: string;
        state: string;
        week: WeekView;
        week_start: string;
    };
    maxQuantity: number;
};
type Editor = { mode: 'plan' | 'edit' | 'assign' | 'cancel'; stock?: Stock };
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
    const [assignmentConfirmed, setAssignmentConfirmed] = useState(false);
    const submitting = useRef(false);
    const stepTitle = useRef<HTMLHeadingElement>(null);
    useEffect(() => {
        if (editor?.mode === 'assign' || editor?.mode === 'edit') {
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
        setAssignmentConfirmed(false);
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
        const advance =
            (event.nativeEvent as SubmitEvent).submitter?.getAttribute(
                'data-action',
            ) === 'next';
        if (editor.mode === 'assign' && !assignmentConfirmed) return;
        if (
            (editor.mode === 'plan' || editor.mode === 'edit') &&
            savedUnchanged
        ) {
            form.clearErrors();
            setAssignmentConfirmed(false);
            setEditor(advance ? { mode: 'assign', stock: editor.stock } : null);
            return;
        }
        submitting.current = true;
        const options = {
            preserveScroll: true,
            preserveState: true,
            onFinish: () => {
                submitting.current = false;
            },
            onSuccess: (page: Page) => {
                if (!advance) {
                    setEditor(null);
                    return;
                }
                const saved = page.flash.stockPlan as Stock | undefined;
                if (!saved?.stock_id) {
                    // A saved plan must never be submitted again as a new plan.
                    setEditor(null);
                    return;
                }
                form.setData({
                    outside_worker_id: saved.outside_worker_id,
                    net_type_id: saved.net_type_id ?? '',
                    planned_quantity: String(saved.planned_quantity),
                    expected_week_start_date: saved.week_start_date,
                    expected: version(saved),
                });
                setAssignmentConfirmed(false);
                setEditor({ mode: 'assign', stock: saved });
            },
        };
        if (editor.mode === 'assign' || editor.mode === 'cancel') {
            if (!editor.stock) {
                submitting.current = false;
                return;
            }
            form.transform((data) => ({
                expected: data.expected,
                confirmed: true,
            }));
            form.post(
                editor.mode === 'assign'
                    ? StockAssignmentController.assign.url(
                          editor.stock.stock_id,
                      )
                    : StockAssignmentController.cancel.url(
                          editor.stock.stock_id,
                      ),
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
    const step = editor?.mode === 'assign' ? 2 : 1;
    return (
        <>
            <Head title="Stock Assignment" />
            <div className="space-y-6 p-5 md:p-8">
                <header className="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <h1 className="text-2xl font-semibold tracking-tight text-brand-blue md:text-3xl">
                            Stock Assignment
                        </h1>
                    </div>
                    <Button disabled={!canPlan} onClick={() => open('plan')}>
                        <Plus aria-hidden="true" className="size-4" /> Plan
                        Stock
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
                        <form
                            onSubmit={filter}
                            className="flex flex-wrap items-end gap-3 rounded-xl border border-ash-200 bg-white p-4"
                        >
                            <div className="w-full space-y-3 border-b border-ash-100 pb-4">
                                <div
                                    role="group"
                                    aria-label="Delivery week"
                                    className="grid w-full grid-cols-2 gap-2 md:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_minmax(0,1fr)_minmax(0,0.65fr)]"
                                >
                                    {(
                                        [
                                            ['previous', 'Previous Weeks'],
                                            ['current', 'Current Week'],
                                            ['upcoming', 'Upcoming Week'],
                                            ['all', 'All Stocks'],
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
                                                className="h-auto min-w-0 flex-col gap-1.5 px-3 py-3"
                                                aria-pressed={week === value}
                                                onClick={() =>
                                                    selectWeek(value)
                                                }
                                            >
                                                <span className="flex items-center justify-center gap-1.5">
                                                    {value === 'current' && (
                                                        <ChevronLeft
                                                            aria-hidden="true"
                                                            className="size-4"
                                                        />
                                                    )}
                                                    {label}
                                                    {value === 'upcoming' && (
                                                        <ChevronRight
                                                            aria-hidden="true"
                                                            className="size-4"
                                                        />
                                                    )}
                                                </span>
                                                <span className="text-[11px] font-normal tabular-nums opacity-80 lg:text-xs">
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
                            <div className="min-w-48 flex-1 space-y-1">
                                <Label htmlFor="stock-search">
                                    Search Worker or Net Type
                                </Label>
                                <Input
                                    id="stock-search"
                                    value={search}
                                    onChange={(event) =>
                                        setSearch(event.target.value)
                                    }
                                    maxLength={160}
                                />
                            </div>
                            <div className="min-w-36 space-y-1">
                                <Label htmlFor="stock-state">Status</Label>
                                <SearchOptions
                                    id="stock-state"
                                    value={state}
                                    onChange={setState}
                                    floating
                                    placeholder="All stocks"
                                    options={[
                                        { value: '', label: 'All stocks' },
                                        { value: 'planned', label: 'Planned' },
                                        {
                                            value: 'assigned',
                                            label: 'Assigned',
                                        },
                                        {
                                            value: 'in_progress',
                                            label: 'In Progress',
                                        },
                                        {
                                            value: 'cancelled',
                                            label: 'Cancelled',
                                        },
                                    ]}
                                />
                            </div>
                            <Button type="submit" variant="outline">
                                <Search aria-hidden="true" className="size-4" />{' '}
                                Apply filters
                            </Button>
                            <Button
                                type="button"
                                variant="ghost"
                                onClick={() => {
                                    setSearch('');
                                    setState('');
                                    router.get(
                                        StockAssignmentController.index.url(),
                                        {
                                            week,
                                            ...(week === 'previous' &&
                                            historicalWeek
                                                ? { week_start: historicalWeek }
                                                : {}),
                                        },
                                        { preserveState: true, replace: true },
                                    );
                                }}
                            >
                                Clear filters
                            </Button>
                        </form>
                        <section
                            aria-label="Stocks"
                            className="grid grid-cols-1 gap-4 md:grid-cols-2"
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
                                        className="flex min-w-0 flex-col gap-3 rounded-xl border border-ash-200 bg-white p-4"
                                    >
                                        <header className="flex items-center gap-3">
                                            <Avatar className="size-10 shrink-0">
                                                <AvatarImage
                                                    src={photo.url(
                                                        stock.outside_worker_id,
                                                    )}
                                                    alt={stock.worker_name}
                                                />
                                                <AvatarFallback>
                                                    {stock.worker_name.slice(
                                                        0,
                                                        1,
                                                    )}
                                                </AvatarFallback>
                                            </Avatar>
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
                                        <dl className="grid grid-cols-2 gap-x-5 gap-y-3 text-sm">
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
                                            <div>
                                                <dt className="text-xs text-ash-500">
                                                    Week Start
                                                </dt>
                                                <dd className="mt-1 font-medium text-brand-blue">
                                                    {formatDate(
                                                        stock.week_start_date,
                                                    )}
                                                </dd>
                                            </div>
                                            <div>
                                                <dt className="text-xs text-ash-500">
                                                    Week End
                                                </dt>
                                                <dd className="mt-1 font-medium text-brand-blue">
                                                    {formatDate(stock.week_end)}
                                                </dd>
                                            </div>
                                        </dl>
                                        <div className="flex flex-wrap gap-2 border-t border-ash-100 pt-3">
                                            {draft && (
                                                <>
                                                    <Button
                                                        disabled={
                                                            !stock.net_type_id
                                                        }
                                                        onClick={() =>
                                                            open(
                                                                'assign',
                                                                stock,
                                                            )
                                                        }
                                                    >
                                                        <PackageCheck
                                                            aria-hidden="true"
                                                            className="size-4"
                                                        />{' '}
                                                        Assign Nets
                                                    </Button>
                                                    <Button
                                                        variant="outline"
                                                        disabled={!canPlan}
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
                                                    <Button
                                                        variant="destructive"
                                                        onClick={() =>
                                                            open(
                                                                'cancel',
                                                                stock,
                                                            )
                                                        }
                                                    >
                                                        Cancel
                                                    </Button>
                                                </>
                                            )}
                                            {fixed && (
                                                <Button
                                                    type="button"
                                                    variant="ghost"
                                                    size="sm"
                                                    className="ml-auto gap-2 text-brand-blue hover:bg-brand-blue-light"
                                                    aria-label={`View Nets for ${stock.worker_name}`}
                                                    onClick={() => {
                                                        setNetRows(null);
                                                        setNetError('');
                                                        setNetStock(stock);
                                                    }}
                                                >
                                                    View Nets
                                                    <Expand
                                                        aria-hidden="true"
                                                        className="size-4"
                                                    />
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
            </div>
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
                open={editor !== null}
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
                            {editor?.mode === 'assign'
                                ? 'Assign Nets'
                                : editor?.mode === 'cancel'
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
                        {editor?.mode !== 'cancel' && (
                            <ol
                                aria-label="Stock planning progress"
                                className="mt-3 flex items-center gap-3 text-sm"
                            >
                                <li
                                    aria-current={
                                        step === 1 ? 'step' : undefined
                                    }
                                    className="flex items-center gap-2 text-brand-blue"
                                >
                                    <span className="grid size-7 place-items-center rounded-md bg-brand-blue text-white">
                                        1
                                    </span>
                                    Plan Stock
                                </li>
                                <li
                                    aria-hidden="true"
                                    className="h-px w-8 shrink-0 bg-ash-200"
                                />
                                <li
                                    aria-current={
                                        step === 2 ? 'step' : undefined
                                    }
                                    className={`flex items-center gap-2 ${step === 2 ? 'text-brand-blue' : 'text-ash-500'}`}
                                >
                                    <span
                                        className={`grid size-7 place-items-center rounded-md ${step === 2 ? 'bg-brand-blue text-white' : 'bg-ash-100 text-ash-500'}`}
                                    >
                                        2
                                    </span>
                                    Assign Nets
                                </li>
                            </ol>
                        )}
                    </DialogHeader>
                    <form
                        key={step}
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
                        ) : editor?.mode === 'assign' ? (
                            <>
                                <dl className="grid grid-cols-2 gap-x-4 gap-y-4 rounded-xl border border-ash-200 bg-ash-50 p-4 text-sm">
                                    {[
                                        ['Worker', editor.stock?.worker_name],
                                        ['Net Type', editor.stock?.type_name],
                                        [
                                            'Quantity',
                                            editor.stock?.planned_quantity.toLocaleString(),
                                        ],
                                        [
                                            'Week Start',
                                            editor.stock
                                                ? formatDate(
                                                      editor.stock
                                                          .week_start_date,
                                                  )
                                                : '',
                                        ],
                                        [
                                            'Week End',
                                            editor.stock
                                                ? formatDate(
                                                      editor.stock.week_end,
                                                  )
                                                : '',
                                        ],
                                    ].map(([label, value]) => (
                                        <div key={label} className="min-w-0">
                                            <dt className="text-xs text-ash-500">
                                                {label}
                                            </dt>
                                            <dd className="mt-1 font-medium break-words text-brand-blue">
                                                {value}
                                            </dd>
                                        </div>
                                    ))}
                                </dl>
                                <p className="text-sm leading-relaxed text-ash-600">
                                    NET assignment cannot be undone. This
                                    creates individually numbered NETs and locks
                                    the Worker, Net Type, quantity and delivery
                                    week. The stock can no longer be edited or
                                    cancelled.
                                </p>
                                <label
                                    htmlFor="confirm-net-assignment"
                                    className="flex cursor-pointer items-start gap-3 rounded-xl border border-ash-200 bg-white p-3 text-sm text-brand-blue"
                                >
                                    <Checkbox
                                        id="confirm-net-assignment"
                                        className="mt-0.5"
                                        checked={assignmentConfirmed}
                                        disabled={form.processing}
                                        onCheckedChange={(checked) =>
                                            setAssignmentConfirmed(
                                                checked === true,
                                            )
                                        }
                                    />
                                    <span>I confirm this NET assignment.</span>
                                </label>
                            </>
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
                                    if (
                                        editor?.mode === 'assign' &&
                                        editor.stock
                                    ) {
                                        setAssignmentConfirmed(false);
                                        setEditor({
                                            mode: 'edit',
                                            stock: editor.stock,
                                        });
                                    } else setEditor(null);
                                }}
                            >
                                {editor?.mode === 'assign' ? 'Back' : 'Cancel'}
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
                                data-action={planning ? 'next' : undefined}
                                disabled={
                                    form.processing ||
                                    (planning &&
                                        !savedUnchanged &&
                                        (!selectedNet || remaining < 1)) ||
                                    (editor?.mode === 'assign' &&
                                        !assignmentConfirmed)
                                }
                            >
                                {form.processing
                                    ? editor?.mode === 'assign'
                                        ? 'Assigning...'
                                        : 'Saving...'
                                    : planning
                                      ? 'Next: Assign Nets'
                                      : editor?.mode === 'assign'
                                        ? 'Assign Nets'
                                        : 'Confirm cancellation'}
                                {planning && (
                                    <ArrowRight
                                        aria-hidden="true"
                                        className="size-4"
                                    />
                                )}
                            </Button>
                        </div>
                    </form>
                </DialogContent>
            </Dialog>
        </>
    );
}
