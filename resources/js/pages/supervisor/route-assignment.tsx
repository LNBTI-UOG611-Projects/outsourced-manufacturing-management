import WeeklyRouteCard, {
    canReviewProposedRoute,
    selectedProposedRoutes,
} from '@/components/application/weekly-route-card';
import { Checkbox } from '@/components/ui/checkbox';
import UpcomingRoutePlanner, {
    type PlanningRoute,
} from '@/components/application/upcoming-route-planner';
import type { UpcomingRouteStop } from '@/components/application/upcoming-route-stops-panel';
import RouteApprovalPanel from '@/components/application/route-approval-panel';
import DirectoryPage from '@/components/application/directory-page';
import { AccountFilterChip } from '@/components/accounts/account-filter-chips';
import AccountSearchInput from '@/components/accounts/account-search-input';
import { Head, Link, router, useForm, usePoll } from '@inertiajs/react';
import { lazy, Suspense, useEffect, useRef, useState } from 'react';
import {
    ChevronDown,
    MapPinned,
    PackageCheck,
    ArrowRight,
    CalendarDays,
} from 'lucide-react';
import {
    cancel as cancelRoute,
    index,
    show,
} from '@/actions/App/Http/Controllers/Supervisor/RouteAssignmentController';
import StockCustodyController from '@/actions/App/Http/Controllers/Supervisor/StockCustodyController';

import { custodyStateLabel, receiptStageLabel } from '@/lib/custody-history';
import { receiptConfirmationTime } from '@/lib/driver-handovers';
import SearchOptions from '@/components/accounts/search-options';
import AccountPanel from '@/components/accounts/account-panel';
import { RoutePreviewProgress } from '@/components/application/journey-progress';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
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
    zone: { zone_id: string; zone_name: string } | null;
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
    routeStops: UpcomingRouteStop[];
    planningRoutes: PlanningRoute[];
    statusCounts: {
        all: number;
        proposed: number;
        approved: number;
        cancelled: number;
    };
    optimizationCounts: {
        all: number;
        optimized: number;
        not_optimized: number;
    };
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

export default function RouteAssignment({
    assignments,
    zone,
    period,
    company,
    drivers,
    canPlan,
    suggestedName,
    routeStops,
    planningRoutes,
    statusCounts,
    optimizationCounts,
    filters,
    weeks,
    viewingPeriod,
}: Props) {
    const [creating, setCreating] = useState(false);
    const [editingAssignment, setEditingAssignment] = useState<string | null>(
        null,
    );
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
    useEffect(() => {
        setSearch(filters.search);
        setRouteStatus(filters.status);
        setOptimizationStatus(filters.optimization);
        setWeek(filters.week);
        setHistoricalWeek(filters.week_start);
    }, [
        filters.search,
        filters.status,
        filters.optimization,
        filters.week,
        filters.week_start,
    ]);
    const applyFilters = (
        view = week,
        previous = historicalWeek,
        status = routeStatus,
        optimization = optimizationStatus,
        query = search,
    ) => {
        router.get(
            index.url(),
            {
                search: query,
                status,
                optimization,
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
    const selectRouteStatus = (status: string) => {
        setRouteStatus(status);
        applyFilters(week, historicalWeek, status);
    };
    const selectOptimizationStatus = (optimization: string) => {
        setOptimizationStatus(optimization);
        applyFilters(week, historicalWeek, routeStatus, optimization);
    };
    const clearSearch = () => {
        setSearch('');
        applyFilters(week, historicalWeek, routeStatus, optimizationStatus, '');
    };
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
    const viewRequest = useRef<AbortController | null>(null);
    const [approvalTarget, setApprovalTarget] = useState<string | null>(null);
    const [lifecycleTarget, setLifecycleTarget] = useState<{
        assignment: RouteAssignment;
        action: 'cancel';
    } | null>(null);
    const lifecycle = useForm({ reason: '' });
    const selectionScope = JSON.stringify([
        zone,
        filters,
        assignments.current_page,
    ]);
    const [selection, setSelection] = useState<{
        scope: string;
        ids: string[];
    }>({ scope: '', ids: [] });
    const selectedRoutes = selectedProposedRoutes(
        assignments.data,
        selection.scope === selectionScope ? selection.ids : [],
    );
    const eligibleRoutes = assignments.data.filter(canReviewProposedRoute);
    const [reviewQueue, setReviewQueue] = useState<string[]>([]);
    const setSelectedIds = (ids: string[]) =>
        setSelection({ scope: selectionScope, ids });
    const closeReview = () => {
        setReviewQueue([]);
        setApprovalTarget(null);
        setLifecycleTarget(null);
    };
    const completeReview = () => {
        const completedId =
            approvalTarget ?? lifecycleTarget?.assignment.assign_id;
        setSelectedIds(
            selectedRoutes
                .filter((route) => route.assign_id !== completedId)
                .map((route) => route.assign_id),
        );
        const remaining = reviewQueue.filter((id) => id !== completedId);
        const next = selectedProposedRoutes(assignments.data, remaining)[0];
        setReviewQueue(
            next ? remaining.slice(remaining.indexOf(next.assign_id)) : [],
        );
        if (approvalTarget) {
            setApprovalTarget(next?.assign_id ?? null);
        } else {
            lifecycle.reset();
            lifecycle.clearErrors();
            setLifecycleTarget(
                next ? { assignment: next, action: 'cancel' } : null,
            );
        }
    };
    const beginReview = (action: 'approve' | 'cancel') => {
        if (selectedRoutes.length === 0) return;
        setReviewQueue(selectedRoutes.map((route) => route.assign_id));
        openLifecycle(selectedRoutes[0], action);
    };

    const openLifecycle = (
        assignment: RouteAssignment,
        action: 'approve' | 'cancel',
    ) => {
        if (action === 'approve') {
            setApprovalTarget(assignment.assign_id);
            return;
        }
        lifecycle.reset();
        lifecycle.clearErrors();
        setLifecycleTarget({ assignment, action });
    };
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
        <DirectoryPage className="text-brand-blue">
            <Head title="Weekly Routes" />
            <header className="flex flex-col gap-4">
                <div>
                    <h1 className="text-2xl font-semibold sm:text-3xl">
                        Weekly Routes
                    </h1>
                </div>
                <Button
                    className="supervisor-planning-cta flex h-auto min-h-11 w-full items-center justify-start gap-3 rounded-md bg-green-700 px-4 py-2.5 text-sm font-semibold text-white shadow-sm transition-colors hover:bg-green-800 focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-green-700 dark:hover:bg-green-800"
                    onClick={() => {
                        setEditingAssignment(null);
                        setCreating(true);
                    }}
                    disabled={!canPlan}
                >
                    <CalendarDays
                        aria-hidden="true"
                        className="size-5 shrink-0"
                    />
                    <span className="flex-1 text-left whitespace-normal">
                        Plan Upcoming Week Routes
                    </span>
                    <ArrowRight
                        aria-hidden="true"
                        className="size-4 shrink-0"
                    />
                </Button>
            </header>
            {!zone ? (
                <div className="rounded-2xl border border-ash-200 bg-white p-8 text-center text-ash-600">
                    You do not currently have an effective zone assignment.
                </div>
            ) : (
                <>
                    <div className="space-y-2">
                        <div
                            role="group"
                            aria-label="Filter routes by status"
                            className="flex flex-wrap gap-2 xl:flex-nowrap"
                        >
                            {[
                                {
                                    value: '',
                                    label: 'All',
                                    count: statusCounts.all,
                                },
                                {
                                    value: 'proposed',
                                    label: 'Proposed',
                                    count: statusCounts.proposed,
                                },
                                {
                                    value: 'approved',
                                    label: 'Approved',
                                    count: statusCounts.approved,
                                },
                                {
                                    value: 'cancelled',
                                    label: 'Cancelled',
                                    count: statusCounts.cancelled,
                                },
                            ].map((item) => (
                                <AccountFilterChip
                                    key={item.value || 'all'}
                                    label={item.label}
                                    count={item.count}
                                    selected={routeStatus === item.value}
                                    disabled={false}
                                    onClick={() =>
                                        selectRouteStatus(item.value)
                                    }
                                    className="flex-1 justify-center whitespace-nowrap"
                                />
                            ))}
                        </div>
                        <div
                            role="group"
                            aria-label="Filter routes by optimization"
                            className="flex flex-wrap gap-2 xl:flex-nowrap"
                        >
                            {[
                                {
                                    value: '',
                                    label: 'All',
                                    count: optimizationCounts.all,
                                },
                                {
                                    value: 'optimized',
                                    label: 'Optimized',
                                    count: optimizationCounts.optimized,
                                },
                                {
                                    value: 'not_optimized',
                                    label: 'Not Optimized',
                                    count: optimizationCounts.not_optimized,
                                },
                            ].map((item) => (
                                <AccountFilterChip
                                    key={item.value || 'all'}
                                    label={item.label}
                                    count={item.count}
                                    selected={optimizationStatus === item.value}
                                    disabled={false}
                                    onClick={() =>
                                        selectOptimizationStatus(item.value)
                                    }
                                    className="flex-1 justify-center whitespace-nowrap"
                                />
                            ))}
                        </div>
                    </div>
                    <form
                        onSubmit={(event) => {
                            event.preventDefault();
                            applyFilters();
                        }}
                        className="flex flex-wrap items-center gap-2 rounded-2xl border border-ash-200 bg-white p-4"
                    >
                        <div className="w-full space-y-2 border-b border-ash-100 pb-2">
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
                                            className="h-auto min-h-12 min-w-0 flex-col gap-0.5 px-3 py-2 text-sm"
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
                            <p aria-live="polite" className="sr-only">
                                {viewingPeriod
                                    ? `${date(viewingPeriod.start)} – ${date(viewingPeriod.end)}`
                                    : week === 'all'
                                      ? 'All delivery weeks'
                                      : 'No previous delivery weeks available.'}
                            </p>
                        </div>
                        <div className="flex w-full min-w-0 flex-wrap items-center gap-2 sm:flex-nowrap">
                            <Label htmlFor="route-search" className="shrink-0">
                                Search routes, Drivers, vehicles or Workers
                            </Label>
                            <div className="min-w-48 flex-1">
                                <AccountSearchInput
                                    id="route-search"
                                    value={search}
                                    appliedValue={filters.search}
                                    loading={false}
                                    onChange={setSearch}
                                    onClear={clearSearch}
                                    placeholder="Search routes, Drivers, vehicles or Workers"
                                />
                            </div>
                        </div>
                    </form>
                    {!canPlan && (
                        <p role="status" className="text-sm text-brand-red">
                            Your zone assignment must cover the complete
                            upcoming delivery week before planning.
                        </p>
                    )}
                    {selectedRoutes.length > 0 && (
                        <div
                            className="flex flex-wrap items-center gap-3 rounded-xl border border-ash-200 bg-brand-blue-light p-3"
                            role="region"
                            aria-label="Selected route actions"
                        >
                            <Checkbox
                                aria-label="Select all eligible routes on this page"
                                checked={
                                    selectedRoutes.length ===
                                    eligibleRoutes.length
                                        ? true
                                        : 'indeterminate'
                                }
                                onCheckedChange={(checked) =>
                                    setSelectedIds(
                                        checked === true
                                            ? eligibleRoutes.map(
                                                  (route) => route.assign_id,
                                              )
                                            : [],
                                    )
                                }
                            />
                            <p className="text-sm font-semibold">
                                {selectedRoutes.length} selected
                            </p>
                            <div className="ml-auto flex flex-wrap gap-2">
                                <Button
                                    size="sm"
                                    onClick={() => beginReview('approve')}
                                >
                                    Approve &amp; Assign NETs (
                                    {selectedRoutes.length})
                                </Button>
                                <Button
                                    size="sm"
                                    variant="outline"
                                    className="border-brand-red text-brand-red hover:bg-brand-red-light hover:text-brand-red"
                                    onClick={() => beginReview('cancel')}
                                >
                                    Cancel Routes ({selectedRoutes.length})
                                </Button>
                            </div>
                            <p className="w-full text-xs text-ash-600">
                                Review and confirm each route separately.
                                Closing stops the remaining reviews; completed
                                actions are retained.
                            </p>
                        </div>
                    )}
                    {selectedRoutes.length === 0 &&
                        eligibleRoutes.length > 0 && (
                            <label className="flex w-fit items-center gap-2 text-sm">
                                <Checkbox
                                    checked={false}
                                    onCheckedChange={(checked) =>
                                        setSelectedIds(
                                            checked === true
                                                ? eligibleRoutes.map(
                                                      (route) =>
                                                          route.assign_id,
                                                  )
                                                : [],
                                        )
                                    }
                                />
                                Select all eligible routes on this page
                            </label>
                        )}
                    <div className="application-results grid content-start gap-5 px-1 pb-2 xl:grid-cols-2">
                        {assignments.data.map((assignment) => (
                            <WeeklyRouteCard
                                key={assignment.assign_id}
                                route={assignment}
                                selected={selectedRoutes.some(
                                    (route) =>
                                        route.assign_id ===
                                        assignment.assign_id,
                                )}
                                onSelect={(checked) =>
                                    setSelectedIds(
                                        checked
                                            ? [
                                                  ...selectedRoutes.map(
                                                      (route) =>
                                                          route.assign_id,
                                                  ),
                                                  assignment.assign_id,
                                              ]
                                            : selectedRoutes
                                                  .filter(
                                                      (route) =>
                                                          route.assign_id !==
                                                          assignment.assign_id,
                                                  )
                                                  .map(
                                                      (route) =>
                                                          route.assign_id,
                                                  ),
                                    )
                                }
                                onEdit={() => {
                                    setEditingAssignment(assignment.assign_id);
                                    setCreating(true);
                                }}
                                onView={() => void view(assignment)}
                                actions={
                                    assignment.needs_handover &&
                                    assignment.route_status === 'approved' &&
                                    assignment.status === 'scheduled' ? (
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
                                    ) : undefined
                                }
                            />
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
                    if (!open && !lifecycle.processing) closeReview();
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
                            lifecycle.post(
                                cancelRoute.url(
                                    lifecycleTarget.assignment.assign_id,
                                ),
                                {
                                    preserveScroll: true,
                                    onSuccess: () => completeReview(),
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
                                onClick={closeReview}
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
            {approvalTarget && (
                <RouteApprovalPanel
                    key={approvalTarget}
                    assignmentId={approvalTarget}
                    onClose={() => {
                        closeReview();
                        router.reload({
                            only: [
                                'assignments',
                                'workers',
                                'drivers',
                                'routeStops',
                                'planningRoutes',
                            ],
                        });
                    }}
                    onComplete={() => {
                        completeReview();
                        router.reload({
                            only: [
                                'assignments',
                                'workers',
                                'drivers',
                                'routeStops',
                                'planningRoutes',
                            ],
                        });
                    }}
                />
            )}
            {creating && (
                <UpcomingRoutePlanner
                    period={period}
                    stops={routeStops}
                    planningRoutes={planningRoutes}
                    drivers={drivers}
                    suggestedName={suggestedName}
                    company={company}
                    initialReview={editingAssignment !== null}
                    onClose={() => setCreating(false)}
                    onComplete={() => {
                        setCreating(false);
                        router.reload({
                            only: [
                                'assignments',
                                'workers',
                                'drivers',
                                'suggestedName',
                                'routeStops',
                                'planningRoutes',
                            ],
                        });
                    }}
                />
            )}
            <AccountPanel
                open={previewOpen}
                onOpenChange={(open) => {
                    setPreviewOpen(open);
                    if (!open) viewRequest.current?.abort();
                }}
                title={preview?.assignment.route_name ?? 'View Route'}
                description="Saved stop order. Read only."
                wide
            >
                <div className="text-brand-blue">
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
                                        <dt className="text-ash-500">Status</dt>
                                        <dd className="mt-1 font-medium capitalize">
                                            {preview.assignment.status.replaceAll(
                                                '_',
                                                ' ',
                                            )}
                                        </dd>
                                    </div>
                                    <div>
                                        <dt className="text-ash-500">Driver</dt>
                                        <dd className="mt-1 font-medium">
                                            {preview.assignment.driver_name}
                                        </dd>
                                    </div>
                                    <div>
                                        <dt className="text-ash-500">
                                            Vehicle
                                        </dt>
                                        <dd className="mt-1 font-medium">
                                            {preview.assignment.vehicle_number}
                                        </dd>
                                    </div>
                                </dl>
                                <RoutePreviewProgress preview={preview} />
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
                                                                worker.delivery
                                                                    ?.receipts ??
                                                                    [],
                                                                'company_to_driver',
                                                            )}
                                                        </dd>
                                                    </div>
                                                    <div>
                                                        <dt className="text-ash-500">
                                                            Worker verification
                                                        </dt>
                                                        <dd>
                                                            {receiptStageLabel(
                                                                worker.delivery
                                                                    ?.receipts ??
                                                                    [],
                                                                'driver_to_worker',
                                                            )}
                                                        </dd>
                                                    </div>
                                                    {worker.departed_at && (
                                                        <div>
                                                            <dt className="text-ash-500">
                                                                Completed time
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
                                                                Current custody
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
                                                                .map((r) => (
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
                                                                        · Not
                                                                        received
                                                                        at
                                                                        confirmation:{' '}
                                                                        {r.not_received_numbers.join(
                                                                            ', ',
                                                                        )}
                                                                    </dd>
                                                                ))}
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
                                    assignmentId={preview.assignment.assign_id}
                                    workers={preview.workers}
                                    selected={preview.workers.map(
                                        (worker) => worker.user_id,
                                    )}
                                />
                            </Suspense>
                        </div>
                    )}
                </div>
            </AccountPanel>
        </DirectoryPage>
    );
}
