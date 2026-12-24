import { Head, Link, router, useForm, usePoll } from '@inertiajs/react';
import {
    lazy,
    Suspense,
    useEffect,
    useRef,
    useState,
    type FormEvent,
    type ReactNode,
} from 'react';
import {
    ArrowDown,
    ArrowUp,
    ChevronDown,
    ChevronRight,
    Expand,
    GripVertical,
    MapPinned,
    PackageCheck,
    Plus,
    Search,
    Trash2,
} from 'lucide-react';
import {
    approve,
    cancel as cancelRoute,
    index,
    nameSuggestion,
    show,
    store,
} from '@/actions/App/Http/Controllers/Supervisor/RouteAssignmentController';
import StockCustodyController from '@/actions/App/Http/Controllers/Supervisor/StockCustodyController';
import JourneyProgress, {
    JourneyProgressRing,
} from '@/components/application/journey-progress';
import { custodyStateLabel, receiptStageLabel } from '@/lib/custody-history';
import { receiptConfirmationTime } from '@/lib/driver-handovers';
import SearchOptions from '@/components/accounts/search-options';
import RouteOptimization from '@/components/application/route-optimization';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { moveRouteStop } from '@/lib/route-stop-order';
import type {
    RouteAssignment,
    RoutePoint,
    RoutePreview,
    RouteWorker,
} from '@/types/route-planning';

const RouteMap = lazy(
    () => import('@/components/application/route-assignment-map'),
);
const date = (value: string) => value.split('-').reverse().join('/');
type DeliveryPeriod = { start: string; end: string };
type WeekView = 'current' | 'upcoming' | 'previous' | 'all';
type Props = {
    assignments: {
        data: RouteAssignment[];
        total: number;
        current_page: number;
        last_page: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    zone: { zone_id: string; zone_name: string; delivery_day: number } | null;
    period: { start: string; end: string } | null;
    company: RoutePoint;
    workers: RouteWorker[];
    drivers: {
        user_id: string;
        name: string;
        vehicle_id: string;
        vehicle_number: string;
    }[];
    canPlan: boolean;
    suggestedName: string;
    filters: {
        search: string;
        status: string;
        optimization: string;
        week: WeekView;
        week_start: string;
    };
    weeks: {
        current: DeliveryPeriod | null;
        upcoming: DeliveryPeriod | null;
        previous: DeliveryPeriod[];
    };
    viewingPeriod: DeliveryPeriod | null;
};

function LoadingMap() {
    return (
        <div
            role="status"
            className="flex min-h-80 animate-pulse items-center justify-center rounded-xl bg-ash-100 text-sm text-ash-600"
        >
            Loading map…
        </div>
    );
}

function RouteSection({
    id,
    title,
    open,
    onToggle,
    children,
}: {
    id: string;
    title: string;
    open: boolean;
    onToggle: () => void;
    children: ReactNode;
}) {
    return (
        <section className="rounded-xl border border-ash-200 bg-white">
            <h3>
                <Button
                    type="button"
                    variant="ghost"
                    id={id + '-trigger'}
                    aria-expanded={open}
                    aria-controls={id}
                    onClick={onToggle}
                    className="h-auto w-full justify-between rounded-xl px-4 py-4 text-left font-semibold hover:bg-brand-blue-light"
                >
                    <span>{title}</span>
                    <ChevronDown
                        aria-hidden="true"
                        className={`size-4 shrink-0 transition-transform duration-200 motion-reduce:transition-none ${open ? 'rotate-180' : ''}`}
                    />
                </Button>
            </h3>
            <div
                id={id}
                role="region"
                aria-labelledby={id + '-trigger'}
                aria-hidden={!open}
                inert={!open}
                className={`grid transition-[grid-template-rows,opacity] duration-200 ease-out motion-reduce:transition-none ${open ? 'grid-rows-[1fr] opacity-100' : 'grid-rows-[0fr] opacity-0'}`}
            >
                <div
                    className={`min-h-0 ${open ? 'overflow-visible' : 'overflow-hidden'}`}
                >
                    <div className="space-y-4 px-4 pt-1 pb-4">{children}</div>
                </div>
            </div>
        </section>
    );
}

export default function RouteAssignment({
    assignments,
    zone,
    period,
    company,
    workers,
    drivers,
    canPlan,
    suggestedName,
    filters,
    weeks,
    viewingPeriod,
}: Props) {
    const [creating, setCreating] = useState(false);
    const [preview, setPreview] = useState<RoutePreview | null>(null);
    const [previewOpen, setPreviewOpen] = useState(false);
    const [previewError, setPreviewError] = useState('');
    const [search, setSearch] = useState(filters.search);
    const [routeStatus, setRouteStatus] = useState(filters.status);
    const [optimizationStatus, setOptimizationStatus] = useState(
        filters.optimization,
    );
    const [week, setWeek] = useState<WeekView>(filters.week);
    const [historicalWeek, setHistoricalWeek] = useState(filters.week_start);
    const applyFilters = (view = week, previous = historicalWeek) => {
        router.get(
            index.url(),
            {
                search,
                status: routeStatus,
                optimization: optimizationStatus,
                week: view,
                ...(view === 'previous' && previous
                    ? { week_start: previous }
                    : {}),
            },
            { preserveState: true, preserveScroll: true, replace: true },
        );
    };
    const selectWeek = (view: WeekView, previous?: string) => {
        const selected =
            view === 'previous'
                ? (previous ??
                  (historicalWeek || weeks.previous[0]?.start || ''))
                : '';
        setWeek(view);
        setHistoricalWeek(selected);
        applyFilters(view, selected);
    };
    const [stopCandidate, setStopCandidate] = useState('');
    const [assignmentOpen, setAssignmentOpen] = useState(true);
    const [stopsOpen, setStopsOpen] = useState(true);
    const [orderAnnouncement, setOrderAnnouncement] = useState('');
    const { start: startProgressPolling, stop: stopProgressPolling } = usePoll(
        15000,
        { only: ['assignments'] },
        { autoStart: false, background: 'pause' },
    );
    const hasActiveJourney = assignments.data.some(
        (assignment) =>
            assignment.status === 'in_progress' ||
            (assignment.status === 'scheduled' &&
                assignment.route_status === 'approved'),
    );
    useEffect(() => {
        if (hasActiveJourney) startProgressPolling();
        else stopProgressPolling();
        return stopProgressPolling;
    }, [hasActiveJourney, startProgressPolling, stopProgressPolling]);
    const dragIndex = useRef<number | null>(null);
    const viewRequest = useRef<AbortController | null>(null);
    const submitting = useRef(false);
    const automaticName = useRef(true);
    const [nameSuggestionError, setNameSuggestionError] = useState('');
    const [lifecycleTarget, setLifecycleTarget] = useState<{
        assignment: RouteAssignment;
        action: 'approve' | 'cancel';
    } | null>(null);
    const lifecycle = useForm({ reason: '' });
    const openLifecycle = (
        assignment: RouteAssignment,
        action: 'approve' | 'cancel',
    ) => {
        lifecycle.reset();
        lifecycle.clearErrors();
        setLifecycleTarget({ assignment, action });
    };
    const form = useForm({
        route_name: suggestedName,
        name_automatic: true,
        driver_id: '',
        schedule_date: period?.start ?? '',
        worker_ids: [] as string[],
    });
    const { setData } = form;
    useEffect(() => {
        if (!creating || !form.data.schedule_date || !form.data.name_automatic)
            return;
        const controller = new AbortController();
        const schedule = form.data.schedule_date;
        void fetch(nameSuggestion.url({ query: { schedule_date: schedule } }), {
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
            signal: controller.signal,
        })
            .then(async (response) => {
                if (!response.ok)
                    throw new Error('Name suggestion unavailable');
                const data: { route_name: string; schedule_date: string } =
                    await response.json();
                if (
                    !controller.signal.aborted &&
                    automaticName.current &&
                    data.schedule_date === schedule
                ) {
                    setData('route_name', data.route_name);
                    setNameSuggestionError('');
                }
            })
            .catch(() => {
                if (!controller.signal.aborted)
                    setNameSuggestionError(
                        'Could not refresh the suggested name. You can enter a custom name.',
                    );
            });
        return () => controller.abort();
    }, [creating, form.data.schedule_date, form.data.name_automatic, setData]);
    const byId = new Map(workers.map((worker) => [worker.user_id, worker]));
    const selectedDriver = drivers.find(
        (driver) => driver.user_id === form.data.driver_id,
    );
    const availableWorkers = workers.filter(
        (worker) => !form.data.worker_ids.includes(worker.user_id),
    );
    const toggle = (id: string) => {
        if (form.processing) return;
        setStopCandidate('');
        form.setData(
            'worker_ids',
            form.data.worker_ids.includes(id)
                ? form.data.worker_ids.filter((value) => value !== id)
                : [...form.data.worker_ids, id],
        );
    };
    const move = (from: number, to: number) => {
        if (form.processing || to < 0 || to >= form.data.worker_ids.length)
            return;
        form.setData(
            'worker_ids',
            moveRouteStop(form.data.worker_ids, from, to),
        );
        setOrderAnnouncement(
            `${byId.get(form.data.worker_ids[from])?.name} moved to stop ${to + 1}.`,
        );
    };
    function create(event: FormEvent) {
        event.preventDefault();
        if (submitting.current || form.processing) return;
        submitting.current = true;
        form.post(store.url(), {
            preserveScroll: true,
            onSuccess: () => {
                setCreating(false);
                form.reset();
            },
            onError: (errors) => {
                if (
                    errors.route_name ||
                    errors.driver_id ||
                    errors.schedule_date
                )
                    setAssignmentOpen(true);
                if (
                    Object.keys(errors).some((key) =>
                        key.startsWith('worker_ids'),
                    )
                )
                    setStopsOpen(true);
            },
            onFinish: () => {
                submitting.current = false;
            },
        });
    }
    async function view(assignment: RouteAssignment) {
        viewRequest.current?.abort();
        const request = new AbortController();
        viewRequest.current = request;
        setPreview(null);
        setPreviewError('');
        setPreviewOpen(true);
        try {
            const response = await fetch(show.url(assignment.assign_id), {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
                signal: request.signal,
            });
            if (!response.ok)
                throw new Error(
                    'This route is unavailable or your zone access has changed.',
                );
            const data: RoutePreview = await response.json();
            if (!request.signal.aborted) setPreview(data);
        } catch (error) {
            if (!request.signal.aborted)
                setPreviewError(
                    error instanceof Error
                        ? error.message
                        : 'Could not load this route.',
                );
        }
    }
    return (
        <div className="space-y-6 p-5 text-brand-blue sm:p-8">
            <Head title="Route Assignment" />
            <div className="flex flex-wrap items-center justify-between gap-4">
                <div>
                    <h1 className="text-2xl font-semibold sm:text-3xl">
                        Route Assignment
                    </h1>
                    <p className="mt-2 text-sm text-ash-600">
                        Plan delivery stops, Driver and vehicle
                        {zone ? ` for ${zone.zone_name}` : ''}.
                    </p>
                </div>
                <Button
                    onClick={() => {
                        form.clearErrors();
                        automaticName.current = true;
                        setNameSuggestionError('');
                        form.setData({
                            route_name: suggestedName,
                            name_automatic: true,
                            schedule_date: period?.start ?? '',
                            driver_id: '',
                            worker_ids: [],
                        });
                        setStopCandidate('');
                        setAssignmentOpen(true);
                        setStopsOpen(true);
                        setOrderAnnouncement('');
                        setCreating(true);
                    }}
                    disabled={!canPlan}
                >
                    <Plus className="size-4" />
                    Create Route
                </Button>
            </div>
            {!zone ? (
                <div className="rounded-2xl border border-ash-200 bg-white p-8 text-center text-ash-600">
                    You do not currently have an effective zone assignment.
                </div>
            ) : (
                <>
                    <form
                        onSubmit={(event) => {
                            event.preventDefault();
                            applyFilters();
                        }}
                        className="flex flex-wrap items-end gap-3 rounded-2xl border border-ash-200 bg-white p-5"
                    >
                        <div className="w-full space-y-3 border-b border-ash-100 pb-4">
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
                                            aria-pressed={week === value}
                                            className="h-auto min-h-16 flex-col gap-1 px-3 py-3"
                                            onClick={() => selectWeek(value)}
                                        >
                                            <span>{label}</span>
                                            <span className="text-xs font-normal opacity-80">
                                                {dates
                                                    ? `${date(dates.start)} – ${date(dates.end)}`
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
                                    <Label htmlFor="route-history-week">
                                        Previous delivery week
                                    </Label>
                                    <SearchOptions
                                        id="route-history-week"
                                        value={historicalWeek}
                                        floating
                                        placeholder="Select previous week"
                                        options={weeks.previous.map(
                                            (entry) => ({
                                                value: entry.start,
                                                label: `${date(entry.start)} – ${date(entry.end)}`,
                                            }),
                                        )}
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
                        </div>
                        <div className="min-w-48 flex-1 space-y-2">
                            <Label htmlFor="route-search">
                                Search routes, Drivers, vehicles or Workers
                            </Label>
                            <Input
                                id="route-search"
                                value={search}
                                onChange={(event) =>
                                    setSearch(event.target.value)
                                }
                                placeholder="Search routes"
                            />
                        </div>
                        <div className="min-w-40 flex-1 space-y-2">
                            <Label htmlFor="route-status-filter">
                                Route status
                            </Label>
                            <SearchOptions
                                id="route-status-filter"
                                value={routeStatus}
                                floating
                                placeholder="All statuses"
                                onChange={setRouteStatus}
                                options={[
                                    { value: '', label: 'All statuses' },
                                    { value: 'proposed', label: 'Proposed' },
                                    { value: 'approved', label: 'Approved' },
                                    { value: 'cancelled', label: 'Cancelled' },
                                ]}
                            />
                        </div>
                        <div className="min-w-40 flex-1 space-y-2">
                            <Label htmlFor="route-optimization-filter">
                                Optimization
                            </Label>
                            <SearchOptions
                                id="route-optimization-filter"
                                value={optimizationStatus}
                                floating
                                placeholder="All optimization states"
                                onChange={setOptimizationStatus}
                                options={[
                                    { value: '', label: 'All' },
                                    { value: 'optimized', label: 'Optimized' },
                                    {
                                        value: 'not_optimized',
                                        label: 'Not Optimized',
                                    },
                                ]}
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
                                setRouteStatus('');
                                setOptimizationStatus('');
                                setWeek('all');
                                setHistoricalWeek('');
                                router.get(
                                    index.url(),
                                    {},
                                    { preserveScroll: true },
                                );
                            }}
                        >
                            Clear filters
                        </Button>
                    </form>
                    {!canPlan && (
                        <p role="status" className="text-sm text-brand-red">
                            Your zone assignment must cover the complete
                            upcoming delivery week before planning.
                        </p>
                    )}
                    <div className="grid gap-5 xl:grid-cols-2">
                        {assignments.data.map((assignment) => (
                            <article
                                key={assignment.assign_id}
                                className="rounded-2xl border border-ash-200 bg-white p-5 sm:p-6"
                            >
                                <div className="flex items-start justify-between gap-3">
                                    <div className="min-w-0">
                                        <h2 className="text-lg font-semibold wrap-break-word">
                                            {assignment.route_name}
                                        </h2>
                                        <p className="mt-1 text-sm text-ash-600">
                                            {date(assignment.schedule_date)}
                                        </p>
                                    </div>
                                    <span
                                        className={`shrink-0 rounded-md px-2.5 py-1 text-xs font-medium capitalize ${assignment.route_status === 'approved' ? 'bg-green-50 text-green-700' : assignment.route_status === 'cancelled' ? 'bg-brand-red-light text-brand-red' : 'bg-brand-blue-light text-brand-blue'}`}
                                    >
                                        {assignment.route_status}
                                    </span>
                                </div>
                                {assignment.status === 'completed' && (
                                    <div
                                        className="float-right mt-3 ml-3"
                                        aria-label="Journey completion"
                                    >
                                        <JourneyProgressRing
                                            completed={
                                                assignment.journey_progress
                                                    .completed
                                            }
                                            total={
                                                assignment.journey_progress
                                                    .total
                                            }
                                        />
                                    </div>
                                )}
                                <span
                                    className={`mt-2 inline-flex rounded-md px-2 py-1 text-xs font-medium ${assignment.optimization_status === 'optimized' ? 'bg-green-50 text-green-700' : 'bg-ash-100 text-ash-600'}`}
                                >
                                    {assignment.optimization_status ===
                                    'optimized'
                                        ? 'Optimized'
                                        : 'Not Optimized'}
                                </span>
                                <p className="mt-3 text-sm font-medium">
                                    {assignment.driver_name}{' '}
                                    <span className="font-normal text-ash-500">
                                        · {assignment.vehicle_number}
                                    </span>
                                </p>
                                <p className="mt-2 text-xs text-ash-500">
                                    {assignment.stop_count} Worker stops
                                </p>
                                <ol
                                    className="mt-2 flex flex-wrap items-center gap-x-1.5 gap-y-2"
                                    aria-label="Worker stop sequence"
                                    title={assignment.stop_names.join(' → ')}
                                >
                                    {assignment.stop_names
                                        .slice(0, 4)
                                        .map((name, position) => (
                                            <li
                                                key={position}
                                                className="flex max-w-full min-w-0 items-center gap-1.5"
                                            >
                                                {position > 0 && (
                                                    <ChevronRight
                                                        aria-hidden="true"
                                                        className="size-3 shrink-0 text-ash-400"
                                                    />
                                                )}
                                                <span className="max-w-full rounded-md bg-brand-blue-light px-2 py-1 text-xs font-medium wrap-break-word text-brand-blue">
                                                    {name}
                                                </span>
                                            </li>
                                        ))}
                                    {assignment.stop_names.length > 4 && (
                                        <li className="text-xs font-medium text-ash-500">
                                            +{assignment.stop_names.length - 4}{' '}
                                            more
                                        </li>
                                    )}
                                </ol>
                                {(assignment.planned_dist_km !== null ||
                                    assignment.estimated_duration_min !==
                                        null) && (
                                    <p className="mt-2 text-xs text-ash-600">
                                        {assignment.planned_dist_km !== null &&
                                            `${assignment.planned_dist_km} km`}
                                        {assignment.planned_dist_km !== null &&
                                            assignment.estimated_duration_min !==
                                                null &&
                                            ' · '}
                                        {assignment.estimated_duration_min !==
                                            null &&
                                            `${assignment.estimated_duration_min} min`}
                                    </p>
                                )}
                                <JourneyProgress
                                    status={assignment.status}
                                    showRing={assignment.status !== 'completed'}
                                    progress={assignment.journey_progress}
                                />
                                <div className="mt-3 flex flex-wrap items-center gap-2 border-t border-ash-100 pt-3">
                                    {assignment.needs_handover &&
                                        assignment.route_status ===
                                            'approved' &&
                                        assignment.status === 'scheduled' && (
                                            <Button asChild size="sm">
                                                <Link
                                                    href={StockCustodyController.index.url(
                                                        {
                                                            query: {
                                                                assignment:
                                                                    assignment.assign_id,
                                                                mode: 'issue',
                                                                week: 'all',
                                                            },
                                                        },
                                                    )}
                                                >
                                                    <PackageCheck className="size-4" />
                                                    Handover
                                                </Link>
                                            </Button>
                                        )}
                                    {assignment.route_status === 'proposed' &&
                                        assignment.status === 'scheduled' &&
                                        Number(assignment.protected_count) ===
                                            0 && (
                                            <Button
                                                size="sm"
                                                disabled={lifecycle.processing}
                                                onClick={() =>
                                                    openLifecycle(
                                                        assignment,
                                                        'approve',
                                                    )
                                                }
                                            >
                                                Approve
                                            </Button>
                                        )}
                                    {assignment.route_status === 'proposed' &&
                                        Number(assignment.protected_count) ===
                                            0 && (
                                            <Button
                                                size="sm"
                                                variant="destructive"
                                                disabled={lifecycle.processing}
                                                onClick={() =>
                                                    openLifecycle(
                                                        assignment,
                                                        'cancel',
                                                    )
                                                }
                                            >
                                                Cancel
                                            </Button>
                                        )}
                                    <Button
                                        variant="ghost"
                                        size="sm"
                                        className="ml-auto"
                                        onClick={() => void view(assignment)}
                                    >
                                        View Route
                                        <Expand className="size-4" />
                                    </Button>
                                </div>
                            </article>
                        ))}
                    </div>
                    {assignments.data.length === 0 && (
                        <div className="rounded-2xl border border-ash-200 bg-white p-10 text-center text-ash-600">
                            <MapPinned className="mx-auto mb-3 size-8 text-ash-400" />
                            No route assignments match this view.
                        </div>
                    )}
                    <div className="flex flex-wrap items-center justify-between gap-3 text-sm">
                        <p className="text-ash-600">
                            {assignments.total} routes · Page{' '}
                            {assignments.current_page} of{' '}
                            {assignments.last_page}
                        </p>
                        <div className="flex gap-2">
                            <Button
                                variant="outline"
                                disabled={!assignments.prev_page_url}
                                onClick={() =>
                                    assignments.prev_page_url &&
                                    router.get(assignments.prev_page_url)
                                }
                            >
                                Previous
                            </Button>
                            <Button
                                variant="outline"
                                disabled={!assignments.next_page_url}
                                onClick={() =>
                                    assignments.next_page_url &&
                                    router.get(assignments.next_page_url)
                                }
                            >
                                Next
                            </Button>
                        </div>
                    </div>
                </>
            )}
            <Dialog
                open={lifecycleTarget !== null}
                onOpenChange={(open) => {
                    if (!open && !lifecycle.processing)
                        setLifecycleTarget(null);
                }}
            >
                <DialogContent className="application-shell overflow-hidden rounded-2xl border border-ash-200 bg-white p-6 text-brand-blue shadow-xl sm:max-w-lg [&>button]:text-ash-500">
                    <DialogHeader>
                        <DialogTitle>
                            {lifecycleTarget?.action === 'cancel'
                                ? 'Cancel Route'
                                : 'Approve Route'}
                        </DialogTitle>
                        <DialogDescription className="text-ash-600">
                            {lifecycleTarget?.assignment.route_name}
                        </DialogDescription>
                    </DialogHeader>
                    <form
                        className="space-y-4"
                        onSubmit={(event) => {
                            event.preventDefault();
                            if (!lifecycleTarget || lifecycle.processing)
                                return;
                            const action =
                                lifecycleTarget.action === 'cancel'
                                    ? cancelRoute
                                    : approve;
                            lifecycle.post(
                                action.url(
                                    lifecycleTarget.assignment.assign_id,
                                ),
                                {
                                    preserveScroll: true,
                                    onSuccess: () => setLifecycleTarget(null),
                                },
                            );
                        }}
                    >
                        {lifecycleTarget?.action === 'cancel' ? (
                            <div className="space-y-2">
                                <Label htmlFor="route-cancellation-reason">
                                    Cancellation reason
                                </Label>
                                <textarea
                                    id="route-cancellation-reason"
                                    required
                                    maxLength={1000}
                                    value={lifecycle.data.reason}
                                    onChange={(event) =>
                                        lifecycle.setData(
                                            'reason',
                                            event.target.value,
                                        )
                                    }
                                    className="min-h-24 w-full rounded-lg border border-ash-300 bg-white px-3 py-2 text-sm text-brand-blue outline-none focus-visible:ring-2 focus-visible:ring-brand-blue/25"
                                />
                                {lifecycle.errors.reason && (
                                    <p
                                        role="alert"
                                        className="text-sm text-brand-red"
                                    >
                                        {lifecycle.errors.reason}
                                    </p>
                                )}
                            </div>
                        ) : (
                            <p className="text-sm text-ash-600">
                                Approve this route for its assigned Driver?
                            </p>
                        )}
                        {(lifecycle.errors as Record<string, string>)
                            .lifecycle && (
                            <p role="alert" className="text-sm text-brand-red">
                                {
                                    (lifecycle.errors as Record<string, string>)
                                        .lifecycle
                                }
                            </p>
                        )}
                        <div className="flex justify-end gap-3">
                            <Button
                                type="button"
                                variant="outline"
                                disabled={lifecycle.processing}
                                onClick={() => setLifecycleTarget(null)}
                            >
                                Back
                            </Button>
                            <Button
                                type="submit"
                                disabled={
                                    lifecycle.processing ||
                                    (lifecycleTarget?.action === 'cancel' &&
                                        !lifecycle.data.reason.trim())
                                }
                                variant={
                                    lifecycleTarget?.action === 'cancel'
                                        ? 'destructive'
                                        : 'default'
                                }
                            >
                                {lifecycle.processing
                                    ? 'Saving…'
                                    : lifecycleTarget?.action === 'cancel'
                                      ? 'Cancel Route'
                                      : 'Approve Route'}
                            </Button>
                        </div>
                    </form>
                </DialogContent>
            </Dialog>
            <Dialog
                open={creating}
                onOpenChange={(open) => {
                    if (!form.processing) setCreating(open);
                }}
            >
                <DialogContent
                    aria-describedby={undefined}
                    className="application-shell flex max-h-[92dvh] w-[calc(100%-2rem)] flex-col overflow-hidden rounded-2xl border border-ash-200 bg-white p-5 text-brand-blue shadow-xl sm:max-w-7xl sm:p-6 [&>button]:text-ash-500"
                >
                    <DialogHeader>
                        <DialogTitle>Create Route</DialogTitle>
                    </DialogHeader>
                    <div className="account-dialog-scroll min-h-0 overflow-y-auto p-1">
                        <form
                            onSubmit={create}
                            className="grid gap-6 lg:grid-cols-2"
                        >
                            <fieldset
                                disabled={form.processing}
                                className="min-w-0 space-y-4"
                            >
                                <RouteSection
                                    id="route-assignment-section"
                                    title="Route Assignment"
                                    open={assignmentOpen}
                                    onToggle={() =>
                                        setAssignmentOpen(!assignmentOpen)
                                    }
                                >
                                    <div className="space-y-2">
                                        <Label htmlFor="route-name">
                                            Route name
                                        </Label>
                                        <Input
                                            id="route-name"
                                            maxLength={180}
                                            value={form.data.route_name}
                                            onChange={(event) => {
                                                automaticName.current =
                                                    event.target.value.trim() ===
                                                    '';
                                                form.setData((data) => ({
                                                    ...data,
                                                    route_name:
                                                        event.target.value,
                                                    name_automatic:
                                                        automaticName.current,
                                                }));
                                            }}
                                            required
                                        />
                                        {nameSuggestionError && (
                                            <p
                                                className="text-xs text-ash-600"
                                                role="status"
                                            >
                                                {nameSuggestionError}
                                            </p>
                                        )}
                                        {form.errors.route_name && (
                                            <p
                                                role="alert"
                                                className="text-sm text-brand-red"
                                            >
                                                {form.errors.route_name}
                                            </p>
                                        )}
                                    </div>
                                    <div className="grid grid-cols-2 gap-4">
                                        <div className="min-w-0 space-y-2">
                                            <Label htmlFor="route-date">
                                                Delivery date
                                            </Label>
                                            <Input
                                                id="route-date"
                                                type="date"
                                                readOnly
                                                value={period?.start ?? ''}
                                            />
                                        </div>
                                        <div className="min-w-0 space-y-2">
                                            <Label htmlFor="route-week-end">
                                                Week end
                                            </Label>
                                            <Input
                                                id="route-week-end"
                                                type="date"
                                                readOnly
                                                value={period?.end ?? ''}
                                            />
                                        </div>
                                    </div>
                                    <div className="grid grid-cols-1 items-start gap-4 sm:grid-cols-2">
                                        <div className="min-w-0 space-y-2">
                                            <Label htmlFor="route-driver">
                                                Driver
                                            </Label>
                                            <SearchOptions
                                                id="route-driver"
                                                value={form.data.driver_id}
                                                options={drivers.map(
                                                    (driver) => ({
                                                        value: driver.user_id,
                                                        label: driver.name,
                                                    }),
                                                )}
                                                placeholder="Select Driver"
                                                onChange={(value) =>
                                                    form.setData(
                                                        'driver_id',
                                                        value,
                                                    )
                                                }
                                                floating
                                            />
                                            {drivers.length === 0 && (
                                                <p className="text-sm text-brand-red">
                                                    No eligible Driver and
                                                    available vehicle for this
                                                    date.
                                                </p>
                                            )}
                                            {form.errors.driver_id && (
                                                <p
                                                    role="alert"
                                                    className="text-sm text-brand-red"
                                                >
                                                    {form.errors.driver_id}
                                                </p>
                                            )}
                                        </div>
                                        <div className="min-w-0 space-y-2">
                                            <Label htmlFor="route-vehicle">
                                                Registered vehicle
                                            </Label>
                                            <Input
                                                id="route-vehicle"
                                                value={
                                                    selectedDriver?.vehicle_number ??
                                                    ''
                                                }
                                                placeholder="Selected automatically"
                                                readOnly
                                            />
                                        </div>
                                    </div>
                                </RouteSection>
                                <RouteSection
                                    id="route-stops-section"
                                    title="Route Stops & Sequence"
                                    open={stopsOpen}
                                    onToggle={() => setStopsOpen(!stopsOpen)}
                                >
                                    <div className="flex items-end gap-3">
                                        <div className="min-w-0 flex-1 space-y-2">
                                            <Label htmlFor="route-worker">
                                                Outside Worker
                                            </Label>
                                            <SearchOptions
                                                id="route-worker"
                                                value={stopCandidate}
                                                options={availableWorkers.map(
                                                    (worker) => ({
                                                        value: worker.user_id,
                                                        label: `${worker.name} - ${worker.employee_code}`,
                                                    }),
                                                )}
                                                placeholder={
                                                    availableWorkers.length
                                                        ? 'Select Worker'
                                                        : 'All eligible Workers added'
                                                }
                                                onChange={setStopCandidate}
                                                floating
                                            />
                                        </div>
                                        <Button
                                            type="button"
                                            disabled={
                                                !stopCandidate ||
                                                !availableWorkers.some(
                                                    (worker) =>
                                                        worker.user_id ===
                                                        stopCandidate,
                                                )
                                            }
                                            onClick={() => {
                                                if (stopCandidate)
                                                    toggle(stopCandidate);
                                            }}
                                        >
                                            <Plus className="size-4" />
                                            Add Stop
                                        </Button>
                                    </div>
                                    <div className="flex items-center justify-between gap-3 text-xs">
                                        <span className="text-ash-600">
                                            Start · Company warehouse
                                        </span>
                                        <span className="font-medium">
                                            {form.data.worker_ids.length} stops
                                        </span>
                                    </div>
                                    <p
                                        className="sr-only"
                                        role="status"
                                        aria-live="polite"
                                    >
                                        {orderAnnouncement}
                                    </p>
                                    {form.data.worker_ids.length === 0 && (
                                        <p className="rounded-lg border border-dashed border-ash-200 px-3 py-5 text-center text-sm text-ash-500">
                                            Add a Worker to start planning the
                                            stop order.
                                        </p>
                                    )}
                                    <ol className="space-y-2">
                                        {form.data.worker_ids.map(
                                            (id, position) => (
                                                <li
                                                    key={id}
                                                    onDragOver={(event) => {
                                                        if (!form.processing)
                                                            event.preventDefault();
                                                    }}
                                                    onDrop={(event) => {
                                                        event.preventDefault();
                                                        if (
                                                            dragIndex.current !==
                                                            null
                                                        )
                                                            move(
                                                                dragIndex.current,
                                                                position,
                                                            );
                                                        dragIndex.current =
                                                            null;
                                                    }}
                                                    className="flex items-center gap-2 rounded-lg border border-ash-200 bg-white p-2"
                                                >
                                                    <Button
                                                        type="button"
                                                        variant="ghost"
                                                        size="icon"
                                                        draggable={
                                                            !form.processing
                                                        }
                                                        className="size-9 shrink-0 cursor-grab text-ash-500 active:cursor-grabbing"
                                                        aria-label={`Reorder ${byId.get(id)?.name}. Use arrow keys or the move buttons.`}
                                                        title="Drag to reorder"
                                                        onDragStart={(
                                                            event,
                                                        ) => {
                                                            dragIndex.current =
                                                                position;
                                                            event.dataTransfer.effectAllowed =
                                                                'move';
                                                            event.dataTransfer.setData(
                                                                'text/plain',
                                                                id,
                                                            );
                                                        }}
                                                        onDragEnd={() => {
                                                            dragIndex.current =
                                                                null;
                                                        }}
                                                        onKeyDown={(event) => {
                                                            if (
                                                                event.key ===
                                                                    'ArrowUp' ||
                                                                event.key ===
                                                                    'ArrowDown'
                                                            ) {
                                                                event.preventDefault();
                                                                move(
                                                                    position,
                                                                    position +
                                                                        (event.key ===
                                                                        'ArrowUp'
                                                                            ? -1
                                                                            : 1),
                                                                );
                                                            }
                                                        }}
                                                    >
                                                        <GripVertical
                                                            aria-hidden="true"
                                                            className="size-4"
                                                        />
                                                    </Button>
                                                    <span className="flex size-7 shrink-0 items-center justify-center rounded-md bg-brand-blue text-xs text-white">
                                                        {position + 1}
                                                    </span>
                                                    <div className="min-w-0 flex-1">
                                                        <p className="truncate text-sm font-medium">
                                                            {byId.get(id)?.name}
                                                        </p>
                                                        <p className="text-xs text-ash-500">
                                                            {
                                                                byId.get(id)
                                                                    ?.employee_code
                                                            }
                                                        </p>
                                                    </div>
                                                    <Button
                                                        type="button"
                                                        variant="ghost"
                                                        size="icon"
                                                        className="size-9 shrink-0"
                                                        disabled={
                                                            position === 0
                                                        }
                                                        aria-label={`Move ${byId.get(id)?.name} up`}
                                                        onClick={() =>
                                                            move(
                                                                position,
                                                                position - 1,
                                                            )
                                                        }
                                                    >
                                                        <ArrowUp className="size-4" />
                                                    </Button>
                                                    <Button
                                                        type="button"
                                                        variant="ghost"
                                                        size="icon"
                                                        className="size-9 shrink-0"
                                                        disabled={
                                                            position ===
                                                            form.data.worker_ids
                                                                .length -
                                                                1
                                                        }
                                                        aria-label={`Move ${byId.get(id)?.name} down`}
                                                        onClick={() =>
                                                            move(
                                                                position,
                                                                position + 1,
                                                            )
                                                        }
                                                    >
                                                        <ArrowDown className="size-4" />
                                                    </Button>
                                                    <Button
                                                        type="button"
                                                        variant="ghost"
                                                        size="icon"
                                                        className="size-9 shrink-0 text-brand-red"
                                                        aria-label={`Remove ${byId.get(id)?.name}`}
                                                        onClick={() =>
                                                            toggle(id)
                                                        }
                                                    >
                                                        <Trash2 className="size-4" />
                                                    </Button>
                                                </li>
                                            ),
                                        )}
                                    </ol>
                                    {Object.entries(form.errors)
                                        .filter(
                                            ([key]) =>
                                                key === 'worker_ids' ||
                                                key.startsWith('worker_ids.'),
                                        )
                                        .map(([key, error]) => (
                                            <p
                                                key={key}
                                                role="alert"
                                                className="text-sm text-brand-red"
                                            >
                                                {error}
                                            </p>
                                        ))}
                                    <RouteOptimization
                                        selected={form.data.worker_ids}
                                        workers={workers}
                                        disabled={form.processing}
                                        onApply={(ids) => {
                                            form.setData('worker_ids', ids);
                                            setOrderAnnouncement(
                                                'Optimized stop order applied. You can still reorder stops before saving.',
                                            );
                                        }}
                                    />
                                </RouteSection>
                                {form.errors.schedule_date && (
                                    <p
                                        role="alert"
                                        className="text-sm text-brand-red"
                                    >
                                        {form.errors.schedule_date}
                                    </p>
                                )}
                                <p className="text-xs leading-relaxed text-ash-600">
                                    The route is proposed and its assignment
                                    scheduled. Existing route approval remains
                                    required before Driver execution.
                                </p>
                                <div className="flex justify-end gap-3 border-t border-ash-100 pt-4">
                                    <Button
                                        type="button"
                                        variant="outline"
                                        onClick={() => setCreating(false)}
                                    >
                                        Cancel
                                    </Button>
                                    <Button
                                        type="submit"
                                        disabled={
                                            form.processing ||
                                            !canPlan ||
                                            !selectedDriver ||
                                            !form.data.worker_ids.length ||
                                            !form.data.route_name.trim()
                                        }
                                    >
                                        {form.processing
                                            ? 'Saving…'
                                            : 'Save Route'}
                                    </Button>
                                </div>
                            </fieldset>
                            <div className="min-w-0 space-y-3 lg:sticky lg:top-0 lg:self-start">
                                <h3 className="text-sm font-semibold">
                                    Route preview
                                </h3>
                                <Suspense fallback={<LoadingMap />}>
                                    <RouteMap
                                        company={company}
                                        workers={workers}
                                        selected={form.data.worker_ids}
                                        onToggle={toggle}
                                    />
                                </Suspense>
                            </div>
                        </form>
                    </div>
                </DialogContent>
            </Dialog>
            <Dialog
                open={previewOpen}
                onOpenChange={(open) => {
                    setPreviewOpen(open);
                    if (!open) viewRequest.current?.abort();
                }}
            >
                <DialogContent className="application-shell flex max-h-[92dvh] w-[calc(100%-2rem)] flex-col overflow-hidden rounded-2xl border border-ash-200 bg-white p-5 text-brand-blue shadow-xl sm:max-w-7xl sm:p-6 [&>button]:text-ash-500">
                    <DialogHeader>
                        <DialogTitle>
                            {preview?.assignment.route_name ?? 'View Route'}
                        </DialogTitle>
                        <DialogDescription>
                            Saved stop order · Read only
                        </DialogDescription>
                    </DialogHeader>
                    <div className="account-dialog-scroll min-h-0 overflow-y-auto p-1">
                        {previewError ? (
                            <p role="alert" className="text-sm text-brand-red">
                                {previewError}
                            </p>
                        ) : !preview ? (
                            <LoadingMap />
                        ) : (
                            <div className="grid gap-6 lg:grid-cols-2">
                                <div className="space-y-5">
                                    <dl className="grid grid-cols-2 gap-4 text-sm">
                                        <div>
                                            <dt className="text-ash-500">
                                                Delivery date
                                            </dt>
                                            <dd className="mt-1 font-medium">
                                                {date(
                                                    preview.assignment
                                                        .schedule_date,
                                                )}
                                            </dd>
                                        </div>
                                        <div>
                                            <dt className="text-ash-500">
                                                Status
                                            </dt>
                                            <dd className="mt-1 font-medium capitalize">
                                                {preview.assignment.status.replaceAll(
                                                    '_',
                                                    ' ',
                                                )}
                                            </dd>
                                        </div>
                                        <div>
                                            <dt className="text-ash-500">
                                                Driver
                                            </dt>
                                            <dd className="mt-1 font-medium">
                                                {preview.assignment.driver_name}
                                            </dd>
                                        </div>
                                        <div>
                                            <dt className="text-ash-500">
                                                Vehicle
                                            </dt>
                                            <dd className="mt-1 font-medium">
                                                {
                                                    preview.assignment
                                                        .vehicle_number
                                                }
                                            </dd>
                                        </div>
                                    </dl>
                                    <p className="rounded-lg bg-brand-blue-light p-3 text-sm">
                                        Start · Company warehouse
                                    </p>
                                    <ol className="space-y-2">
                                        {preview.workers.map((worker) => (
                                            <li
                                                key={worker.user_id}
                                                className="rounded-lg border border-ash-200 text-sm"
                                            >
                                                <details className="group">
                                                    <summary className="flex cursor-pointer list-none items-center gap-3 p-3">
                                                        <span
                                                            className={`flex size-7 shrink-0 items-center justify-center rounded-md text-xs text-white ${worker.visit_status === 'completed' ? 'bg-green-700' : 'bg-brand-blue'}`}
                                                        >
                                                            {worker.stop_sequence ??
                                                                '—'}
                                                        </span>
                                                        <div className="min-w-0 flex-1">
                                                            <p className="font-medium break-words">
                                                                {worker.name}
                                                            </p>
                                                            <p className="text-xs text-ash-500">
                                                                {
                                                                    worker.employee_code
                                                                }
                                                            </p>
                                                        </div>
                                                        <ChevronDown className="size-4 shrink-0 transition-transform group-open:rotate-180" />
                                                    </summary>
                                                    <dl className="space-y-2 border-t border-ash-100 p-3 text-xs">
                                                        <div>
                                                            <dt className="text-ash-500">
                                                                Arrival
                                                            </dt>
                                                            <dd>
                                                                {worker.arrived_at
                                                                    ? 'Arrived'
                                                                    : 'Not arrived'}
                                                                {worker.visit_status ===
                                                                'skipped'
                                                                    ? ' · Skipped'
                                                                    : ''}
                                                            </dd>
                                                        </div>
                                                        {worker.arrived_at && (
                                                            <div>
                                                                <dt className="text-ash-500">
                                                                    Arrival time
                                                                </dt>
                                                                <dd>
                                                                    {receiptConfirmationTime(
                                                                        worker.arrived_at,
                                                                    )}
                                                                </dd>
                                                            </div>
                                                        )}
                                                        <div>
                                                            <dt className="text-ash-500">
                                                                Company receipt
                                                            </dt>
                                                            <dd>
                                                                {receiptStageLabel(
                                                                    worker
                                                                        .delivery
                                                                        ?.receipts ??
                                                                        [],
                                                                    'company_to_driver',
                                                                )}
                                                            </dd>
                                                        </div>
                                                        <div>
                                                            <dt className="text-ash-500">
                                                                Worker
                                                                verification
                                                            </dt>
                                                            <dd>
                                                                {receiptStageLabel(
                                                                    worker
                                                                        .delivery
                                                                        ?.receipts ??
                                                                        [],
                                                                    'driver_to_worker',
                                                                )}
                                                            </dd>
                                                        </div>
                                                        {worker.departed_at && (
                                                            <div>
                                                                <dt className="text-ash-500">
                                                                    Completed
                                                                    time
                                                                </dt>
                                                                <dd>
                                                                    {receiptConfirmationTime(
                                                                        worker.departed_at,
                                                                    )}
                                                                </dd>
                                                            </div>
                                                        )}
                                                        {worker.delivery && (
                                                            <div>
                                                                <dt className="text-ash-500">
                                                                    Current
                                                                    custody
                                                                </dt>
                                                                <dd className="font-medium">
                                                                    {custodyStateLabel(
                                                                        worker
                                                                            .delivery
                                                                            .counts,
                                                                        worker
                                                                            .delivery
                                                                            .custody_status,
                                                                    )}
                                                                </dd>
                                                                <dd>
                                                                    Company{' '}
                                                                    {
                                                                        worker
                                                                            .delivery
                                                                            .counts
                                                                            .company
                                                                    }{' '}
                                                                    · Driver{' '}
                                                                    {
                                                                        worker
                                                                            .delivery
                                                                            .counts
                                                                            .driver
                                                                    }{' '}
                                                                    · Worker{' '}
                                                                    {
                                                                        worker
                                                                            .delivery
                                                                            .counts
                                                                            .worker
                                                                    }{' '}
                                                                    · Pending{' '}
                                                                    {
                                                                        worker
                                                                            .delivery
                                                                            .counts
                                                                            .pending
                                                                    }
                                                                </dd>
                                                                {worker.delivery.receipts
                                                                    .filter(
                                                                        (r) =>
                                                                            r.not_received >
                                                                            0,
                                                                    )
                                                                    .map(
                                                                        (r) => (
                                                                            <dd
                                                                                key={
                                                                                    r.handover_id
                                                                                }
                                                                                className="mt-1 break-words text-brand-red"
                                                                            >
                                                                                {r.type ===
                                                                                'company_to_driver'
                                                                                    ? 'Company receipt'
                                                                                    : 'Worker receipt'}{' '}
                                                                                ·
                                                                                Not
                                                                                received
                                                                                at
                                                                                confirmation:{' '}
                                                                                {r.not_received_numbers.join(
                                                                                    ', ',
                                                                                )}
                                                                            </dd>
                                                                        ),
                                                                    )}
                                                            </div>
                                                        )}
                                                    </dl>
                                                </details>
                                            </li>
                                        ))}
                                    </ol>
                                </div>
                                <Suspense fallback={<LoadingMap />}>
                                    <RouteMap
                                        completed={
                                            preview.assignment.status ===
                                            'completed'
                                        }
                                        company={preview.company}
                                        assignmentId={
                                            preview.assignment.assign_id
                                        }
                                        workers={preview.workers}
                                        selected={preview.workers.map(
                                            (worker) => worker.user_id,
                                        )}
                                    />
                                </Suspense>
                            </div>
                        )}
                    </div>
                </DialogContent>
            </Dialog>
        </div>
    );
}
