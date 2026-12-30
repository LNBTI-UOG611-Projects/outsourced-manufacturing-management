import { lazy, Suspense, useEffect, useMemo, useRef, useState } from 'react';
import {
    ArrowDown,
    ArrowUp,
    CalendarDays,
    GripVertical,
    Plus,
    Sparkles,
} from 'lucide-react';
import { toast } from 'sonner';
import AccountPanel from '@/components/accounts/account-panel';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { RouteConfigurationRow } from '@/components/application/weekly-route-planner';
import {
    optimize as optimizeStops,
    optimizeWeekly,
    preview as roadPreview,
    index,
} from '@/actions/App/Http/Controllers/Supervisor/RouteAssignmentController';
import { inclusiveDeliveryWeek } from '@/lib/driver-handovers';
import { postAllocation } from '@/lib/weekly-stock-allocation';
import type { RoutePoint, RouteWorker } from '@/types/route-planning';
import {
    assignRouteStop,
    moveRouteStop,
    reorderRouteStop,
    routeStopsCoveredOnce,
    type RouteDraft,
} from '@/lib/weekly-route-plan';
import type { UpcomingRouteStop } from '@/components/application/upcoming-route-stops-panel';

const RouteMap = lazy(
    () => import('@/components/application/route-assignment-map'),
);
type Driver = {
    user_id: string;
    name: string;
    vehicle_id: string;
    vehicle_number: string;
};
export type PlanningRoute = {
    assignment_id: string;
    route_name: string;
    editable: boolean;
    driver_id: string;
    vehicle_id: string;
    worker_ids: string[];
    expected: { route: string; assignment: string };
};
type Road = {
    geometry: { type: string; coordinates: [number, number][] };
    distance_km: number;
    duration_seconds: number;
};
type Suggested = {
    routes?: (Road & { key: string; worker_ids: string[] })[];
    message?: string;
    errors?: Record<string, string[]>;
};
type PlanningMode = 'manual' | null;
const date = (value: string) =>
    new Intl.DateTimeFormat('en-GB', {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
        timeZone: 'UTC',
    }).format(new Date(`${value}T00:00:00Z`));
const create = (name: string): RouteDraft => ({
    key: crypto.randomUUID(),
    route_name: name,
    name_automatic: true,
    driver_id: '',
    worker_ids: [],
});
const message = (
    data: { message?: string; errors?: Record<string, string[]> } | null,
    fallback: string,
) =>
    data?.errors
        ? Object.values(data.errors).flat().join(' ')
        : (data?.message ?? fallback);

function OptimizationAction({
    loading,
    label,
}: {
    loading: boolean;
    label: string;
}) {
    return (
        <span aria-live="polite" className="inline-flex items-center gap-2">
            <Sparkles
                aria-hidden="true"
                className={`size-4 ${loading ? 'motion-safe:animate-pulse' : ''}`}
            />
            <span>{loading ? 'Generating route plan' : label}</span>
            {loading && (
                <span
                    aria-hidden="true"
                    className="inline-flex items-end gap-0.5"
                >
                    <span className="size-1 rounded-full bg-current motion-safe:animate-bounce" />
                    <span className="size-1 rounded-full bg-current [animation-delay:150ms] motion-safe:animate-bounce" />
                    <span className="size-1 rounded-full bg-current [animation-delay:300ms] motion-safe:animate-bounce" />
                </span>
            )}
        </span>
    );
}

export default function UpcomingRoutePlanner({
    period,
    stops,
    planningRoutes,
    drivers,
    suggestedName,
    company,
    initialReview = false,
    onClose,
    onComplete,
}: {
    period: { start: string; end: string } | null;
    stops: UpcomingRouteStop[];
    planningRoutes: PlanningRoute[];
    drivers: Driver[];
    suggestedName: string;
    company: RoutePoint;
    initialReview?: boolean;
    onClose: () => void;
    onComplete: () => void;
}) {
    const [step, setStep] = useState(initialReview ? 2 : 0);
    const [drafts, setDrafts] = useState<RouteDraft[]>(() => {
        const existing = planningRoutes
            .filter((route) => route.editable)
            .map((route) => ({
                key: route.assignment_id,
                assignment_id: route.assignment_id,
                route_name: route.route_name,
                name_automatic: false,
                driver_id: route.driver_id,
                vehicle_id: route.vehicle_id,
                worker_ids: route.worker_ids,
                expected: route.expected,
            }));
        return existing.length ? existing : [create(suggestedName)];
    });
    const [roads, setRoads] = useState<Record<string, Road>>({});
    const [active, setActive] = useState(drafts[0].key);
    const [mode, setMode] = useState<PlanningMode>(
        initialReview ? 'manual' : null,
    );
    const [selectedRouteKeys, setSelectedRouteKeys] = useState<string[]>([]);
    const [error, setError] = useState('');
    const [busy, setBusy] = useState(false);
    const [optimizing, setOptimizing] = useState(false);
    const working = useRef(false);
    const locked = useMemo(
        () =>
            new Set(
                planningRoutes
                    .filter((route) => !route.editable)
                    .flatMap((route) => route.worker_ids),
            ),
        [planningRoutes],
    );
    const available = useMemo(
        () => stops.filter((stop) => !locked.has(stop.user_id)),
        [stops, locked],
    );
    const byId = useMemo(
        () => new Map(available.map((stop) => [stop.user_id, stop])),
        [available],
    );
    const existingIds = planningRoutes
        .filter((route) => route.editable)
        .map((route) => route.assignment_id);
    const selected = drafts.find((draft) => draft.key === active) ?? drafts[0];
    const unassigned = available.filter(
        (stop) =>
            !drafts.some((draft) => draft.worker_ids.includes(stop.user_id)),
    );
    const week = period ? inclusiveDeliveryWeek(period) : null;
    const selectedRoutes = drafts.filter((draft) =>
        selectedRouteKeys.includes(draft.key),
    );

    function update(key: string, changes: Partial<RouteDraft>) {
        setDrafts((items) =>
            items.map((item) =>
                item.key === key ? { ...item, ...changes } : item,
            ),
        );
        setRoads((items) => {
            const next = { ...items };
            delete next[key];
            return next;
        });
    }
    function canOptimize() {
        if (
            !period ||
            !available.length ||
            drafts.length > available.length ||
            drafts.length > drivers.length ||
            drafts.some(
                (draft) =>
                    !draft.route_name.trim() ||
                    !draft.driver_id ||
                    !draft.vehicle_id,
            ) ||
            new Set(drafts.map((draft) => draft.driver_id)).size !==
                drafts.length
        ) {
            setError(
                'Give each route a name and a different eligible Driver. Each route needs at least one Worker.',
            );
            return false;
        }
        return true;
    }
    async function optimize() {
        if (!selectedRouteKeys.length) {
            setError('Select at least one route to optimize.');
            return;
        }
        if (selectedRoutes.length === 1) {
            await optimizeRoute(selectedRoutes[0].key);
            return;
        }
        if (!canOptimize() || working.current || !period) return;
        const fixedIds = new Set(
            drafts
                .filter((draft) => !selectedRouteKeys.includes(draft.key))
                .flatMap((draft) => draft.worker_ids),
        );
        const pool = available
            .filter((stop) => !fixedIds.has(stop.user_id))
            .map((stop) => stop.user_id);
        if (pool.length < selectedRoutes.length) {
            setError('Each selected route needs at least one eligible Worker.');
            return;
        }
        working.current = true;
        setBusy(true);
        setOptimizing(true);
        setError('');
        try {
            const { response, data } = await postAllocation<Suggested>(
                optimizeWeekly.url(),
                {
                    planning_mode: 'stops',
                    expected_week_start_date: period.start,
                    editing_assignment_ids: existingIds,
                    worker_ids: available.map((stop) => stop.user_id),
                    selected_route_keys: selectedRouteKeys,
                    routes: drafts.map((draft) => ({
                        key: draft.key,
                        driver_id: draft.driver_id,
                        vehicle_id: draft.vehicle_id,
                        worker_ids: draft.worker_ids,
                    })),
                },
            );
            if (!response.ok || !data?.routes)
                throw new Error(
                    message(
                        data,
                        'Road optimization is unavailable. Your plan is preserved.',
                    ),
                );
            const ids = data.routes.flatMap((route) => route.worker_ids);
            const routeKeys = new Set(selectedRouteKeys);
            if (
                data.routes.length !== selectedRoutes.length ||
                new Set(data.routes.map((route) => route.key)).size !==
                    selectedRoutes.length ||
                ids.length !== pool.length ||
                new Set(ids).size !== pool.length ||
                ids.some((id) => !pool.includes(id)) ||
                data.routes.some(
                    (route) =>
                        !routeKeys.has(route.key) ||
                        !route.worker_ids.length ||
                        !route.geometry ||
                        !Number.isFinite(route.distance_km) ||
                        !Number.isFinite(route.duration_seconds),
                )
            )
                throw new Error(
                    'The suggestion did not cover every eligible Worker exactly once. Nothing was saved.',
                );
            const next = drafts.map((draft) =>
                selectedRouteKeys.includes(draft.key)
                    ? {
                          ...draft,
                          worker_ids: data.routes!.find(
                              (route) => route.key === draft.key,
                          )!.worker_ids,
                      }
                    : draft,
            );
            const previews = Object.fromEntries(
                data.routes.map((route) => [
                    route.key,
                    {
                        geometry: route.geometry,
                        distance_km: route.distance_km,
                        duration_seconds: route.duration_seconds,
                    },
                ]),
            );
            setDrafts(next);
            setRoads((current) => ({ ...current, ...previews }));
            setMode('manual');
            setActive(selectedRoutes[0].key);
        } catch (failure) {
            setError((failure as Error).message);
        } finally {
            working.current = false;
            setBusy(false);
            setOptimizing(false);
        }
    }
    async function preview(draft: RouteDraft): Promise<Road> {
        const { response, data } = await postAllocation<
            Road & { message?: string; errors?: Record<string, string[]> }
        >(roadPreview.url(), {
            planning_mode: 'stops',
            worker_ids: draft.worker_ids,
        });
        if (
            !response.ok ||
            !data?.geometry ||
            !Number.isFinite(data.distance_km) ||
            !Number.isFinite(data.duration_seconds)
        )
            throw new Error(
                message(
                    data,
                    'Road preview is unavailable. Your plan is preserved.',
                ),
            );
        return data;
    }
    useEffect(() => {
        if (!initialReview) return;
        let cancelled = false;
        Promise.all(
            drafts
                .filter((draft) => draft.worker_ids.length)
                .map(
                    async (draft) => [draft.key, await preview(draft)] as const,
                ),
        )
            .then((pairs) => {
                if (!cancelled) setRoads(Object.fromEntries(pairs));
            })
            .catch((failure: Error) => {
                if (!cancelled) setError(failure.message);
            });
        return () => {
            cancelled = true;
        };
        // Initial route membership is a snapshot. Edits use apply() after this load.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);
    function changeStops(next: RouteDraft[], changed: string[]) {
        setDrafts(next);
        setRoads((current) => {
            const updated = { ...current };
            changed.forEach((key) => delete updated[key]);
            return updated;
        });
        setError('');
    }
    function assign(workerId: string, destination: string) {
        if (busy) return;
        try {
            changeStops(
                assignRouteStop(
                    drafts,
                    destination,
                    workerId,
                    available.map((stop) => stop.user_id),
                ),
                [destination],
            );
        } catch (failure) {
            setError((failure as Error).message);
        }
    }
    function reorder(key: string, from: number, to: number) {
        if (from === to || busy) return;
        try {
            changeStops(reorderRouteStop(drafts, key, from, to), [key]);
        } catch (failure) {
            setError((failure as Error).message);
        }
    }
    function transfer(source: string, destination: string, worker: string) {
        if (busy || source === destination) return;
        try {
            changeStops(
                moveRouteStop(
                    drafts,
                    source,
                    destination,
                    worker,
                    drafts.find((draft) => draft.key === destination)!
                        .worker_ids.length,
                ),
                [source, destination],
            );
        } catch (failure) {
            setError((failure as Error).message);
        }
    }
    async function calculateManualRoutes() {
        if (
            !canOptimize() ||
            !routeStopsCoveredOnce(
                drafts,
                available.map((stop) => stop.user_id),
            ) ||
            working.current
        ) {
            if (!working.current) {
                setError(
                    'Assign every eligible Worker to exactly one route before calculating road previews.',
                );
            }
            return;
        }
        working.current = true;
        setBusy(true);
        setError('');
        try {
            for (const draft of drafts) {
                if (!roads[draft.key]) {
                    const road = await preview(draft);
                    setRoads((current) => ({ ...current, [draft.key]: road }));
                }
            }
        } catch (failure) {
            setError((failure as Error).message);
        } finally {
            working.current = false;
            setBusy(false);
        }
    }
    async function optimizeRoute(key: string) {
        const draft = drafts.find((route) => route.key === key);
        if (!draft || working.current) return;
        if (!draft.worker_ids.length) {
            setError('Assign a Worker before optimizing this route.');
            return;
        }
        if (draft.worker_ids.length > 20) {
            setError(
                'This route has more than 20 stops. Use manual ordering and calculate its road preview.',
            );
            return;
        }
        working.current = true;
        setBusy(true);
        setOptimizing(true);
        setError('');
        try {
            if (draft.worker_ids.length === 1) {
                const road = await preview(draft);
                setRoads((current) => ({ ...current, [key]: road }));
                return;
            }
            const { response, data } = await postAllocation<{
                optimized?: Road & { worker_ids: string[] };
                message?: string;
                errors?: Record<string, string[]>;
            }>(optimizeStops.url(), {
                planning_mode: 'stops',
                worker_ids: draft.worker_ids,
            });
            const optimized = data?.optimized;
            if (
                !response.ok ||
                !optimized ||
                optimized.worker_ids.length !== draft.worker_ids.length ||
                new Set(optimized.worker_ids).size !==
                    draft.worker_ids.length ||
                optimized.worker_ids.some(
                    (id) => !draft.worker_ids.includes(id),
                ) ||
                !optimized.geometry ||
                !Number.isFinite(optimized.distance_km) ||
                !Number.isFinite(optimized.duration_seconds)
            ) {
                throw new Error(
                    message(
                        data,
                        'This route could not be optimized. Its current stop order is unchanged.',
                    ),
                );
            }
            setDrafts((current) =>
                current.map((route) =>
                    route.key === key
                        ? { ...route, worker_ids: optimized.worker_ids }
                        : route,
                ),
            );
            setRoads((current) => ({
                ...current,
                [key]: {
                    geometry: optimized.geometry,
                    distance_km: optimized.distance_km,
                    duration_seconds: optimized.duration_seconds,
                },
            }));
        } catch (failure) {
            setError((failure as Error).message);
        } finally {
            working.current = false;
            setBusy(false);
            setOptimizing(false);
        }
    }
    async function save() {
        if (
            !period ||
            working.current ||
            drafts.some((draft) => !roads[draft.key])
        )
            return;
        if (
            !routeStopsCoveredOnce(
                drafts,
                available.map((stop) => stop.user_id),
            )
        ) {
            setError('Every eligible Worker must appear in exactly one route.');
            return;
        }
        working.current = true;
        setBusy(true);
        setError('');
        try {
            const { response, data } = await postAllocation<{
                message?: string;
                errors?: Record<string, string[]>;
            }>(`${index.url()}/save-upcoming`, {
                confirmed: true,
                expected_week_start_date: period.start,
                routes: drafts.map((draft) => ({
                    key: draft.key,
                    route_name: draft.route_name,
                    name_automatic: draft.name_automatic,
                    driver_id: draft.driver_id,
                    vehicle_id: draft.vehicle_id,
                    worker_ids: draft.worker_ids,
                    ...(draft.expected ? { expected: draft.expected } : {}),
                })),
            });
            if (!response.ok)
                throw new Error(
                    message(
                        data,
                        'The save result is unknown. Refresh before retrying.',
                    ),
                );
            toast.success(
                'Proposed routes saved. Individual NETs are assigned during approval.',
                { position: 'bottom-right' },
            );
            onComplete();
        } catch (failure) {
            setError((failure as Error).message);
        } finally {
            working.current = false;
            setBusy(false);
        }
    }
    return (
        <>
            <AccountPanel
                open
                onOpenChange={(open) => {
                    if (!open && !busy) onClose();
                }}
                title="Plan Upcoming Week Routes"
                description="Review stops, configure Drivers, then review proposed routes."
                wide
                header={
                    <div className="flex flex-wrap items-center gap-3">
                        {week && (
                            <div className="inline-flex items-center gap-2 rounded-lg bg-brand-blue-light px-3 py-2 text-brand-blue">
                                <CalendarDays
                                    className="size-5"
                                    aria-hidden="true"
                                />
                                <div>
                                    <p className="text-xs text-ash-600">
                                        Upcoming delivery week
                                    </p>
                                    <p className="text-sm font-medium">
                                        {date(week.start)} – {date(week.end)}
                                    </p>
                                </div>
                            </div>
                        )}
                        <ol className="flex flex-wrap items-center gap-2 text-sm">
                            {[
                                'Review Stops',
                                'Create Routes & Assign Drivers',
                                'Review Routes',
                            ].map((label, position) => (
                                <li
                                    key={label}
                                    className={`flex items-center gap-1.5 ${position === step ? 'text-brand-blue' : 'text-ash-500'}`}
                                >
                                    <span
                                        className={`grid size-7 place-items-center rounded-md ${position === step ? 'bg-brand-blue text-white' : 'bg-ash-100'}`}
                                    >
                                        {position + 1}
                                    </span>
                                    <span>{label}</span>
                                    {position < 2 && (
                                        <span className="ml-1 h-px w-4 bg-ash-200" />
                                    )}
                                </li>
                            ))}
                        </ol>
                    </div>
                }
                footer={
                    <>
                        <Button
                            variant="outline"
                            onClick={step ? () => setStep(step - 1) : onClose}
                            disabled={busy}
                        >
                            {step ? 'Back' : 'Cancel'}
                        </Button>
                        {step === 0 && available.length > 0 && (
                            <Button onClick={() => setStep(1)}>
                                Next: Create Routes
                            </Button>
                        )}
                        {step === 1 && (
                            <Button
                                onClick={() => {
                                    if (!canOptimize()) return;
                                    setMode('manual');
                                    setStep(2);
                                    setActive(drafts[0].key);
                                    setError('');
                                }}
                                disabled={busy || !available.length}
                            >
                                Next: Review Routes
                            </Button>
                        )}
                        {step === 2 && mode === 'manual' && (
                            <>
                                <Button
                                    className="bg-green-700 text-white hover:bg-green-800"
                                    onClick={() => void optimize()}
                                    disabled={
                                        busy || selectedRouteKeys.length === 0
                                    }
                                >
                                    <OptimizationAction
                                        loading={optimizing}
                                        label={`Optimize Selected Routes (${selectedRouteKeys.length})`}
                                    />
                                </Button>
                                <Button
                                    variant="outline"
                                    onClick={() => void calculateManualRoutes()}
                                    disabled={busy || unassigned.length > 0}
                                >
                                    {busy
                                        ? 'Calculating…'
                                        : 'Calculate Road Previews'}
                                </Button>
                            </>
                        )}
                        {step === 2 && (
                            <Button
                                onClick={() => void save()}
                                disabled={
                                    busy ||
                                    unassigned.length > 0 ||
                                    !routeStopsCoveredOnce(
                                        drafts,
                                        available.map((stop) => stop.user_id),
                                    ) ||
                                    drafts.some((draft) => !roads[draft.key])
                                }
                            >
                                {busy ? 'Saving…' : 'Save Proposed Routes'}
                            </Button>
                        )}
                    </>
                }
            >
                {optimizing ? (
                    <div
                        role="status"
                        aria-live="polite"
                        className="flex min-h-[60vh] flex-col items-center justify-center gap-4 text-center"
                    >
                        <div className="relative grid size-20 place-items-center rounded-full bg-brand-blue-light text-brand-blue shadow-sm">
                            <span className="absolute inset-2 rounded-full border border-brand-blue/20 motion-safe:animate-pulse" />
                            <Sparkles
                                aria-hidden="true"
                                className="size-9 motion-safe:animate-pulse"
                            />
                        </div>
                        <div className="space-y-1">
                            <p className="text-lg font-semibold text-brand-blue">
                                Generating your route plan
                            </p>
                            <p className="text-sm text-ash-600">
                                Checking road distances and balancing Worker
                                stops…
                            </p>
                        </div>
                        <div
                            aria-hidden="true"
                            className="flex items-center gap-1.5 text-brand-blue"
                        >
                            <span className="size-2 rounded-full bg-current motion-safe:animate-bounce" />
                            <span className="size-2 rounded-full bg-current [animation-delay:150ms] motion-safe:animate-bounce" />
                            <span className="size-2 rounded-full bg-current [animation-delay:300ms] motion-safe:animate-bounce" />
                        </div>
                    </div>
                ) : (
                    <>
                        {error && (
                            <p
                                role="alert"
                                className="rounded-lg bg-red-50 p-3 text-sm text-brand-red"
                            >
                                {error}
                            </p>
                        )}
                        {step === 0 &&
                            (available.length ? (
                                <div className="grid gap-3 sm:grid-cols-2">
                                    {available.map((stop) => (
                                        <article
                                            key={stop.user_id}
                                            className="min-w-0 space-y-2 rounded-xl border border-ash-200 bg-white p-3"
                                        >
                                            <div>
                                                <h2 className="font-semibold text-brand-blue">
                                                    {stop.name}
                                                </h2>
                                                <p className="text-xs text-ash-600">
                                                    {stop.employee_code}
                                                </p>
                                            </div>
                                            <p className="text-sm">
                                                <span className="text-green-700">
                                                    Handover:
                                                </span>{' '}
                                                {stop.handing_over.length
                                                    ? stop.handing_over
                                                          .map(
                                                              (item) =>
                                                                  `${item.type_name} (${item.quantity} NETs)`,
                                                          )
                                                          .join(', ')
                                                    : 'None (0 NETs)'}
                                            </p>
                                            <p className="text-sm">
                                                <span className="text-brand-blue">
                                                    Collection:
                                                </span>{' '}
                                                {stop.collecting.length
                                                    ? stop.collecting
                                                          .map(
                                                              (item) =>
                                                                  `${item.type_name} (${item.quantity} NETs)`,
                                                          )
                                                          .join(', ')
                                                    : 'None (0 NETs)'}
                                            </p>
                                        </article>
                                    ))}
                                </div>
                            ) : (
                                <p
                                    role="status"
                                    className="rounded-xl bg-ash-100 p-5 text-sm text-ash-600"
                                >
                                    No deliveries or collections are required
                                    for the upcoming week.
                                </p>
                            ))}
                        {step === 1 && (
                            <div className="space-y-3">
                                <div className="flex flex-wrap items-center gap-3 rounded-xl border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-900">
                                    <Checkbox
                                        id="select-all-routes"
                                        className="data-[state=checked]:border-green-700 data-[state=checked]:bg-green-700 data-[state=checked]:text-white"
                                        checked={
                                            drafts.length > 0 &&
                                            selectedRouteKeys.length ===
                                                drafts.length
                                        }
                                        onCheckedChange={(checked) =>
                                            setSelectedRouteKeys(
                                                checked === true
                                                    ? drafts.map(
                                                          (draft) => draft.key,
                                                      )
                                                    : [],
                                            )
                                        }
                                    />
                                    <label
                                        htmlFor="select-all-routes"
                                        className="cursor-pointer font-semibold"
                                    >
                                        Automatically optimize all routes
                                    </label>
                                    <span className="text-green-800/80">
                                        {selectedRouteKeys.length} of{' '}
                                        {drafts.length} selected · Unticked
                                        routes stay manual
                                    </span>
                                </div>
                                {drafts.map((draft, position) => (
                                    <RouteConfigurationRow
                                        key={draft.key}
                                        draft={draft}
                                        position={position}
                                        drivers={drivers}
                                        usedDrivers={drafts
                                            .filter(
                                                (item) =>
                                                    item.key !== draft.key,
                                            )
                                            .map((item) => item.driver_id)}
                                        removable={
                                            !draft.assignment_id &&
                                            drafts.length >
                                                Math.max(existingIds.length, 1)
                                        }
                                        onRemove={() => {
                                            setDrafts((items) =>
                                                items.filter(
                                                    (item) =>
                                                        item.key !== draft.key,
                                                ),
                                            );
                                            setSelectedRouteKeys((keys) =>
                                                keys.filter(
                                                    (key) => key !== draft.key,
                                                ),
                                            );
                                        }}
                                        onChange={(changes) =>
                                            update(draft.key, changes)
                                        }
                                        selected={selectedRouteKeys.includes(
                                            draft.key,
                                        )}
                                        onSelectedChange={(checked) =>
                                            setSelectedRouteKeys((keys) =>
                                                checked
                                                    ? [...keys, draft.key]
                                                    : keys.filter(
                                                          (key) =>
                                                              key !== draft.key,
                                                      ),
                                            )
                                        }
                                    />
                                ))}
                                <Button
                                    variant="outline"
                                    onClick={() =>
                                        setDrafts((items) => {
                                            const match =
                                                suggestedName.match(
                                                    /^(.*R)(\d+)$/,
                                                );
                                            const name = match
                                                ? `${match[1]}${String(Number(match[2]) + items.length).padStart(match[2].length, '0')}`
                                                : `${suggestedName} ${items.length + 1}`;
                                            return [...items, create(name)];
                                        })
                                    }
                                    disabled={
                                        drafts.length >=
                                        Math.min(
                                            available.length,
                                            drivers.length,
                                        )
                                    }
                                >
                                    <Plus className="size-4" /> Add Route
                                </Button>
                                {existingIds.length > 0 && (
                                    <p className="text-sm text-ash-600">
                                        Existing Proposed routes can be adjusted
                                        in Manual Mode.
                                    </p>
                                )}
                            </div>
                        )}
                        {step === 2 && selected && (
                            <div
                                className={
                                    mode === 'manual'
                                        ? 'grid gap-4 xl:grid-cols-[minmax(14rem,0.65fr)_minmax(0,2fr)]'
                                        : 'space-y-4'
                                }
                            >
                                {mode === 'manual' && (
                                    <section className="min-w-0 space-y-3 self-start rounded-xl border border-ash-200 bg-ash-50 p-3">
                                        <div className="flex flex-wrap items-center justify-between gap-2">
                                            <h2 className="font-semibold text-brand-blue">
                                                Available Worker stops
                                            </h2>
                                            <span
                                                className="text-sm text-ash-600"
                                                aria-live="polite"
                                            >
                                                {unassigned.length} unassigned
                                            </span>
                                        </div>
                                        {unassigned.length ? (
                                            <div className="grid gap-2 sm:grid-cols-2 xl:grid-cols-1">
                                                {unassigned.map((stop) => (
                                                    <div
                                                        key={stop.user_id}
                                                        className="flex min-w-0 items-center justify-between gap-2 rounded-lg border border-ash-200 bg-white p-2"
                                                    >
                                                        <div className="min-w-0">
                                                            <p className="truncate text-sm font-medium text-brand-blue">
                                                                {stop.name}
                                                            </p>
                                                            <p className="text-xs text-ash-600">
                                                                {
                                                                    stop.employee_code
                                                                }
                                                            </p>
                                                            <p className="text-xs text-ash-600">
                                                                Handover:{' '}
                                                                {stop.handing_over.reduce(
                                                                    (
                                                                        sum,
                                                                        item,
                                                                    ) =>
                                                                        sum +
                                                                        item.quantity,
                                                                    0,
                                                                )}{' '}
                                                                · Collection:{' '}
                                                                {stop.collecting.reduce(
                                                                    (
                                                                        sum,
                                                                        item,
                                                                    ) =>
                                                                        sum +
                                                                        item.quantity,
                                                                    0,
                                                                )}{' '}
                                                                NETs
                                                            </p>
                                                        </div>
                                                        <Button
                                                            size="sm"
                                                            aria-label={`Add ${stop.name} to ${selected.route_name}`}
                                                            disabled={busy}
                                                            onClick={() =>
                                                                assign(
                                                                    stop.user_id,
                                                                    selected.key,
                                                                )
                                                            }
                                                        >
                                                            Add to route
                                                        </Button>
                                                    </div>
                                                ))}
                                            </div>
                                        ) : (
                                            <p className="text-sm text-green-700">
                                                Every eligible Worker has been
                                                assigned to a route.
                                            </p>
                                        )}
                                    </section>
                                )}
                                <div className="min-w-0 space-y-4">
                                    <div className="flex flex-wrap gap-2">
                                        {drafts.map((draft) => (
                                            <Button
                                                key={draft.key}
                                                variant={
                                                    draft.key === selected.key
                                                        ? 'default'
                                                        : 'outline'
                                                }
                                                onClick={() =>
                                                    setActive(draft.key)
                                                }
                                            >
                                                {draft.route_name}
                                            </Button>
                                        ))}
                                    </div>
                                    <div className="grid gap-4 lg:grid-cols-2">
                                        <section className="space-y-3">
                                            <div className="flex flex-wrap items-start justify-between gap-2">
                                                <div>
                                                    <h2 className="font-semibold text-brand-blue">
                                                        {selected.route_name}
                                                    </h2>
                                                    <p className="text-sm text-ash-600">
                                                        {
                                                            drivers.find(
                                                                (driver) =>
                                                                    driver.user_id ===
                                                                    selected.driver_id,
                                                            )?.name
                                                        }{' '}
                                                        ·{' '}
                                                        {
                                                            drivers.find(
                                                                (driver) =>
                                                                    driver.user_id ===
                                                                    selected.driver_id,
                                                            )?.vehicle_number
                                                        }
                                                    </p>
                                                </div>
                                            </div>
                                            <ol className="space-y-2">
                                                {selected.worker_ids.map(
                                                    (id, position) => (
                                                        <li
                                                            key={id}
                                                            draggable={
                                                                mode ===
                                                                    'manual' &&
                                                                !busy
                                                            }
                                                            onDragStart={(
                                                                event,
                                                            ) => {
                                                                if (
                                                                    mode ===
                                                                    'manual'
                                                                )
                                                                    event.dataTransfer.setData(
                                                                        'text/plain',
                                                                        String(
                                                                            position,
                                                                        ),
                                                                    );
                                                            }}
                                                            onDragOver={(
                                                                event,
                                                            ) => {
                                                                if (
                                                                    mode ===
                                                                    'manual'
                                                                )
                                                                    event.preventDefault();
                                                            }}
                                                            onDrop={(event) => {
                                                                if (
                                                                    mode !==
                                                                    'manual'
                                                                )
                                                                    return;
                                                                event.preventDefault();
                                                                reorder(
                                                                    selected.key,
                                                                    Number(
                                                                        event.dataTransfer.getData(
                                                                            'text/plain',
                                                                        ),
                                                                    ),
                                                                    position,
                                                                );
                                                            }}
                                                            className="flex items-center gap-2 rounded-lg border border-ash-200 p-2 text-sm"
                                                        >
                                                            {mode ===
                                                                'manual' && (
                                                                <GripVertical
                                                                    aria-label="Drag to reorder"
                                                                    className="size-4 shrink-0 text-ash-500"
                                                                />
                                                            )}
                                                            <span className="grid size-6 shrink-0 place-items-center rounded-md bg-brand-blue-light">
                                                                {position + 1}
                                                            </span>
                                                            <span className="min-w-0 flex-1">
                                                                {byId.get(id)
                                                                    ?.name ??
                                                                    id}
                                                            </span>
                                                            {mode ===
                                                                'manual' && (
                                                                <>
                                                                    <Button
                                                                        variant="ghost"
                                                                        size="icon"
                                                                        aria-label={`Move ${byId.get(id)?.name} up`}
                                                                        disabled={
                                                                            busy ||
                                                                            position ===
                                                                                0
                                                                        }
                                                                        onClick={() =>
                                                                            reorder(
                                                                                selected.key,
                                                                                position,
                                                                                position -
                                                                                    1,
                                                                            )
                                                                        }
                                                                    >
                                                                        <ArrowUp className="size-4" />
                                                                    </Button>
                                                                    <Button
                                                                        variant="ghost"
                                                                        size="icon"
                                                                        aria-label={`Move ${byId.get(id)?.name} down`}
                                                                        disabled={
                                                                            busy ||
                                                                            position ===
                                                                                selected
                                                                                    .worker_ids
                                                                                    .length -
                                                                                    1
                                                                        }
                                                                        onClick={() =>
                                                                            reorder(
                                                                                selected.key,
                                                                                position,
                                                                                position +
                                                                                    1,
                                                                            )
                                                                        }
                                                                    >
                                                                        <ArrowDown className="size-4" />
                                                                    </Button>
                                                                    <select
                                                                        aria-label={`Move ${byId.get(id)?.name} to another route`}
                                                                        title="Move to another route"
                                                                        className="h-8 max-w-28 shrink-0 rounded-md border border-brand-blue/25 bg-brand-blue-light px-2 text-xs font-medium text-brand-blue disabled:opacity-50"
                                                                        value=""
                                                                        disabled={
                                                                            busy ||
                                                                            drafts.length <
                                                                                2 ||
                                                                            selected
                                                                                .worker_ids
                                                                                .length <
                                                                                2
                                                                        }
                                                                        onChange={(
                                                                            event,
                                                                        ) =>
                                                                            transfer(
                                                                                selected.key,
                                                                                event
                                                                                    .target
                                                                                    .value,
                                                                                id,
                                                                            )
                                                                        }
                                                                    >
                                                                        <option value="">
                                                                            Move
                                                                            to…
                                                                        </option>
                                                                        {drafts
                                                                            .filter(
                                                                                (
                                                                                    draft,
                                                                                ) =>
                                                                                    draft.key !==
                                                                                    selected.key,
                                                                            )
                                                                            .map(
                                                                                (
                                                                                    draft,
                                                                                ) => (
                                                                                    <option
                                                                                        key={
                                                                                            draft.key
                                                                                        }
                                                                                        value={
                                                                                            draft.key
                                                                                        }
                                                                                    >
                                                                                        {
                                                                                            draft.route_name
                                                                                        }
                                                                                    </option>
                                                                                ),
                                                                            )}
                                                                    </select>
                                                                </>
                                                            )}
                                                        </li>
                                                    ),
                                                )}
                                            </ol>
                                        </section>
                                        {roads[selected.key] ? (
                                            <Suspense
                                                fallback={
                                                    <div className="min-h-80 animate-pulse rounded-xl bg-ash-100" />
                                                }
                                            >
                                                <RouteMap
                                                    company={company}
                                                    workers={selected.worker_ids
                                                        .map((id) =>
                                                            byId.get(id),
                                                        )
                                                        .filter(Boolean)
                                                        .map(
                                                            (stop) =>
                                                                ({
                                                                    user_id:
                                                                        stop!
                                                                            .user_id,
                                                                    name: stop!
                                                                        .name,
                                                                    employee_code:
                                                                        stop!
                                                                            .employee_code,
                                                                    latitude:
                                                                        stop!
                                                                            .latitude,
                                                                    longitude:
                                                                        stop!
                                                                            .longitude,
                                                                }) as RouteWorker,
                                                        )}
                                                    selected={
                                                        selected.worker_ids
                                                    }
                                                    initialPreview={
                                                        roads[selected.key]
                                                    }
                                                    fixedView
                                                />
                                            </Suspense>
                                        ) : (
                                            <div
                                                role="status"
                                                className="flex min-h-80 items-center justify-center rounded-xl bg-ash-100 text-sm text-ash-600"
                                            >
                                                {selected.worker_ids.length ===
                                                0
                                                    ? 'Assign a Worker to this route.'
                                                    : 'Calculate road previews to see the route map and distance.'}
                                            </div>
                                        )}
                                    </div>
                                </div>
                            </div>
                        )}
                    </>
                )}
            </AccountPanel>
        </>
    );
}
