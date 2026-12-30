import { lazy, Suspense, useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';
import { CalendarDays, Check, Plus, RefreshCw, Trash2 } from 'lucide-react';
import {
    index,
    store,
    edit,
    update,
    optimizeWeekly,
} from '@/actions/App/Http/Controllers/Supervisor/RouteAssignmentController';
import StockAssignmentController from '@/actions/App/Http/Controllers/Supervisor/StockAssignmentController';
import AccountPanel from '@/components/accounts/account-panel';
import { Checkbox } from '@/components/ui/checkbox';
import SearchOptions from '@/components/accounts/search-options';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { postAllocation } from '@/lib/weekly-stock-allocation';
import { inclusiveDeliveryWeek } from '@/lib/driver-handovers';
import {
    routeCoverage,
    weeklyQuantityBatch,
    routeSavePayload,
    saveRoutePlan,
    type RouteDraft,
} from '@/lib/weekly-route-plan';
import type { RoutePoint, RouteWorker } from '@/types/route-planning';

const RouteMap = lazy(
    () => import('@/components/application/route-assignment-map'),
);
type Driver = {
    user_id: string;
    name: string;
    vehicle_number: string;
    vehicle_id: string;
};
type Context = {
    workers: RouteWorker[];
    drivers: Driver[];
    period: { start: string; end: string } | null;
    suggestedName: string;
    canPlan: boolean;
};
type Stock = {
    stock_id: string;
    outside_worker_id: string;
    worker_name: string;
    net_type_id: string;
    type_name: string;
    planned_quantity: number;
    week_start_date: string;
    status: string;
    item_count: number;
};
type StockData = {
    quantityWorkerIds: string[];
    stocks: { data: Stock[]; last_page: number };
    workers: {
        user_id: string;
        name: string;
        employee_code: string;
        capacity_percent?: string;
        stock_id: string | null;
        nets: {
            net_type_id: string;
            type_name: string;
            weekly_capacity: number;
            remaining: number;
        }[];
    }[];
    period: { start: string; end: string } | null;
    canPlan: boolean;
    maxQuantity: number;
};
type EditData = Context & {
    route_name: string;
    driver_id: string;
    schedule_date: string;
    worker_ids: string[];
    expected: { route: string; assignment: string };
};
const steps = [
    'Assign Quantities',
    'Create Routes & Assign Drivers',
    'Optimize & Review',
];

export function StockQuantityRow({
    worker,
    stock,
    input,
    busy,
    canPlan,
    maxQuantity,
    showCapacityAvailability = false,
    onChange,
}: {
    worker: StockData['workers'][number];
    stock?: Stock;
    input: { net: string; quantity: string };
    busy: boolean;
    canPlan: boolean;
    maxQuantity: number;
    showCapacityAvailability?: boolean;
    onChange: (value: { net: string; quantity: string }) => void;
}) {
    const fixed = Boolean(
        stock && (stock.status !== 'planned' || stock.item_count > 0),
    );
    const selected = worker.nets.find((net) => net.net_type_id === input.net);
    const remaining = Math.min(
        maxQuantity,
        (selected?.remaining ?? 0) +
            (stock?.status === 'planned' && stock.net_type_id === input.net
                ? stock.planned_quantity
                : 0),
    );
    return (
        <article className="space-y-3 rounded-xl border border-ash-200 p-3">
            <div className="grid items-center gap-3 sm:grid-cols-[minmax(0,1fr)_minmax(0,1.2fr)_6rem]">
                <div className="min-w-0">
                    <p className="font-semibold text-brand-blue">
                        {worker.name}
                    </p>
                    <p className="text-sm text-ash-500">
                        {worker.employee_code}
                    </p>
                </div>
                {fixed ? (
                    <p className="text-sm">{stock?.type_name}</p>
                ) : (
                    <div className="min-w-0 space-y-1">
                        <Label
                            htmlFor={`stock-net-${worker.user_id}`}
                            className="sr-only"
                        >
                            NET Type for {worker.name}
                        </Label>
                        <div className="flex flex-wrap items-center gap-2">
                            <div className="min-w-0 flex-1">
                                <SearchOptions
                                    id={`stock-net-${worker.user_id}`}
                                    value={input.net}
                                    options={worker.nets.map((net) => ({
                                        value: net.net_type_id,
                                        label: net.type_name,
                                    }))}
                                    placeholder="Select NET Type"
                                    onChange={(net) => {
                                        const selectedNet = worker.nets.find(
                                            (entry) =>
                                                entry.net_type_id === net,
                                        );
                                        const available = selectedNet
                                            ? Math.min(
                                                  maxQuantity,
                                                  selectedNet.remaining +
                                                      (stock?.status ===
                                                          'planned' &&
                                                      stock.net_type_id === net
                                                          ? stock.planned_quantity
                                                          : 0),
                                              )
                                            : 0;
                                        onChange({
                                            ...input,
                                            net,
                                            quantity:
                                                showCapacityAvailability &&
                                                available > 0
                                                    ? String(available)
                                                    : showCapacityAvailability
                                                      ? ''
                                                      : input.quantity,
                                        });
                                    }}
                                />
                            </div>
                            {selected && !showCapacityAvailability && (
                                <p className="shrink-0 text-xs text-ash-500">
                                    Max quantity: {remaining}
                                </p>
                            )}
                        </div>
                        {worker.nets.length === 0 && (
                            <p className="text-xs text-ash-500">
                                No qualified NET types
                            </p>
                        )}
                    </div>
                )}
                <div>
                    <Label
                        htmlFor={`stock-quantity-${worker.user_id}`}
                        className="sr-only"
                    >
                        Quantity for {worker.name}
                    </Label>
                    <Input
                        id={`stock-quantity-${worker.user_id}`}
                        type="number"
                        min={1}
                        max={remaining}
                        step={1}
                        placeholder="Quantity"
                        value={input.quantity}
                        disabled={
                            busy ||
                            fixed ||
                            !canPlan ||
                            !selected ||
                            remaining < 1
                        }
                        onChange={(event) => {
                            const value = event.target.value;
                            const quantity = /^\d+$/.test(value)
                                ? String(Math.min(Number(value), remaining))
                                : value;
                            onChange({ ...input, quantity });
                        }}
                    />
                </div>
            </div>
            {fixed && (
                <p className="text-xs text-ash-500">
                    {stock?.item_count} numbered NETs assigned
                </p>
            )}
            {showCapacityAvailability && selected && (
                <p className="text-xs text-ash-600">
                    {Number(worker.capacity_percent ?? '100').toLocaleString(
                        undefined,
                        { maximumFractionDigits: 2 },
                    )}
                    % available · Maximum {selected.weekly_capacity} NETs
                </p>
            )}
        </article>
    );
}

export function RouteConfigurationRow({
    draft,
    position,
    drivers,
    usedDrivers,
    removable,
    onRemove,
    onChange,
    selected,
    onSelectedChange,
}: {
    draft: RouteDraft;
    position: number;
    drivers: Driver[];
    usedDrivers: string[];
    removable: boolean;
    onRemove: () => void;
    onChange: (changes: Partial<RouteDraft>) => void;
    selected?: boolean;
    onSelectedChange?: (selected: boolean) => void;
}) {
    const locked = Boolean(draft.saved_id || draft.uncertain);
    const selectedDriver = drivers.find(
        (driver) => driver.user_id === draft.driver_id,
    );
    return (
        <article
            className={`space-y-3 rounded-xl border p-3 ${selected ? 'border-green-300 bg-green-50/50' : 'border-ash-200'}`}
        >
            <div className="flex items-center justify-between gap-3">
                <div className="flex items-center gap-2">
                    {onSelectedChange && (
                        <Checkbox
                            id={`auto-optimize-${draft.key}`}
                            aria-label={`Automatically optimize Route ${position + 1}`}
                            className="data-[state=checked]:border-green-700 data-[state=checked]:bg-green-700 data-[state=checked]:text-white"
                            checked={selected ?? false}
                            onCheckedChange={(checked) =>
                                onSelectedChange(checked === true)
                            }
                        />
                    )}
                    <h3 className="font-semibold text-brand-blue">
                        Route {position + 1}
                    </h3>
                    {onSelectedChange && (
                        <label
                            htmlFor={`auto-optimize-${draft.key}`}
                            className={`cursor-pointer text-xs font-medium ${selected ? 'text-green-800' : 'text-ash-600'}`}
                        >
                            Automatic optimization
                        </label>
                    )}
                </div>
                {removable && (
                    <Button
                        variant="ghost"
                        size="icon"
                        aria-label={`Remove Route ${position + 1}`}
                        disabled={locked}
                        onClick={onRemove}
                    >
                        <Trash2 className="size-4" />
                    </Button>
                )}
            </div>
            <div className="grid gap-3 md:grid-cols-2 lg:grid-cols-[minmax(0,2fr)_minmax(0,1.2fr)_minmax(0,0.8fr)]">
                <div className="min-w-0 space-y-1">
                    <Label htmlFor={`config-name-${draft.key}`}>
                        Route name
                    </Label>
                    <Input
                        id={`config-name-${draft.key}`}
                        value={draft.route_name}
                        maxLength={180}
                        disabled={locked}
                        onChange={(event) =>
                            onChange({
                                route_name: event.target.value,
                                name_automatic: false,
                            })
                        }
                    />
                </div>
                <div className="min-w-0 space-y-1">
                    <Label htmlFor={`config-driver-${draft.key}`}>Driver</Label>
                    <SearchOptions
                        id={`config-driver-${draft.key}`}
                        value={draft.driver_id}
                        options={drivers
                            .filter(
                                (driver) =>
                                    !usedDrivers.includes(driver.user_id),
                            )
                            .map((driver) => ({
                                value: driver.user_id,
                                label: driver.name,
                            }))}
                        placeholder="Select Driver"
                        onChange={(id) => {
                            if (!locked)
                                onChange({
                                    driver_id: id,
                                    vehicle_id: drivers.find(
                                        (driver) => driver.user_id === id,
                                    )?.vehicle_id,
                                });
                        }}
                    />
                </div>
                <div className="min-w-0 space-y-1">
                    <Label htmlFor={`config-vehicle-${draft.key}`}>
                        Registered vehicle
                    </Label>
                    <Input
                        id={`config-vehicle-${draft.key}`}
                        value={selectedDriver?.vehicle_number ?? ''}
                        placeholder="Select a Driver"
                        readOnly
                        tabIndex={-1}
                        className="cursor-default bg-ash-50"
                    />
                </div>
            </div>
        </article>
    );
}

export function RouteWorkerSequence({
    ids,
    names,
    quantities,
}: {
    ids: string[];
    names: Map<string, string>;
    quantities: Record<string, number>;
}) {
    return (
        <ol aria-label="Optimized Worker stop sequence" className="space-y-2">
            {ids.map((id, position) => (
                <li
                    key={id}
                    className="flex items-center gap-2 rounded-lg bg-ash-50 p-2 text-sm"
                >
                    <span className="grid size-6 shrink-0 place-items-center rounded-md bg-brand-blue-light text-brand-blue">
                        {position + 1}
                    </span>
                    <span className="min-w-0 flex-1">
                        {names.get(id) ?? id}
                    </span>
                    <span className="shrink-0 text-ash-600">
                        {quantities[id] ?? 0} NETs
                    </span>
                </li>
            ))}
        </ol>
    );
}

async function read<T>(url: string, signal?: AbortSignal): Promise<T> {
    const response = await fetch(url, {
        credentials: 'same-origin',
        headers: { Accept: 'application/json', 'X-IOMDMS-Planning': 'guided' },
        cache: 'no-store',
        signal,
    });
    if (
        !response.ok ||
        !response.headers.get('content-type')?.includes('application/json')
    )
        throw new Error(
            'Could not load the authorized planning data. Refresh and check your session.',
        );
    return response.json() as Promise<T>;
}

export default function WeeklyRoutePlanner({
    initial,
    company,
    assignmentId,
    onClose,
    onComplete,
}: {
    initial: Context;
    company: RoutePoint;
    assignmentId?: string;
    onClose: () => void;
    onComplete: () => void;
}) {
    const [context, setContext] = useState(initial);
    const [stockData, setStockData] = useState<StockData | null>(null);
    const [loading, setLoading] = useState(true);
    const [step, setStep] = useState(0);
    const [drafts, setDrafts] = useState<RouteDraft[]>([]);
    const [active, setActive] = useState('');
    const [stockInputs, setStockInputs] = useState<
        Record<string, { net: string; quantity: string }>
    >({});
    const [reviewReady, setReviewReady] = useState(false);
    const [preview, setPreview] = useState<
        Record<
            string,
            {
                ids: string;
                geometry: { type: string; coordinates: [number, number][] };
                distance_km: number;
                duration_seconds: number;
            }
        >
    >({});
    const optimizationRequest = useRef<AbortController | null>(null);
    const [optimizing, setOptimizing] = useState(false);
    const [retryAt, setRetryAt] = useState(0);
    useEffect(() => () => optimizationRequest.current?.abort(), []);
    const [error, setError] = useState('');
    const [busy, setBusy] = useState(false);
    const [notice, setNotice] = useState('');
    const [discard, setDiscard] = useState(false);
    const [quantityConfirmation, setQuantityConfirmation] = useState(false);
    const [quantityConfirmed, setQuantityConfirmed] = useState(false);
    const working = useRef(false);
    const initialized = useRef(false);

    async function reload(signal?: AbortSignal) {
        const stock = await read<StockData>(
            StockAssignmentController.index.url({
                query: { week: assignmentId ? 'all' : 'upcoming' },
            }),
            signal,
        );
        if (stock.stocks.last_page > 100)
            throw new Error(
                'Too many stocks to load safely. Use Stock Assignment to narrow the workload.',
            );
        const rows = [...stock.stocks.data];
        for (let page = 2; page <= stock.stocks.last_page; page++) {
            const next = await read<StockData>(
                StockAssignmentController.index.url({
                    query: { week: assignmentId ? 'all' : 'upcoming', page },
                }),
                signal,
            );
            rows.push(...next.stocks.data);
        }
        const current = await read<Context>(index.url(), signal);
        if (assignmentId) {
            const saved = await read<EditData>(edit.url(assignmentId), signal);
            current.workers = saved.workers;
            current.drivers = saved.drivers;
            current.period = saved.period;
            current.canPlan = saved.canPlan;
            if (!initialized.current) {
                const draft: RouteDraft = {
                    key: assignmentId,
                    assignment_id: assignmentId,
                    expected: saved.expected,
                    route_name: saved.route_name,
                    name_automatic: false,
                    driver_id: saved.driver_id,
                    vehicle_id: saved.drivers.find(
                        (driver) => driver.user_id === saved.driver_id,
                    )?.vehicle_id,
                    worker_ids: saved.worker_ids,
                };
                setDrafts([draft]);
                setActive(draft.key);
                initialized.current = true;
            }
        }
        if (signal?.aborted) return;
        setStockData({
            ...stock,
            stocks: {
                ...stock.stocks,
                data: rows.filter(
                    (entry) => entry.week_start_date === current.period?.start,
                ),
            },
        });
        setContext(current);
    }
    useEffect(() => {
        const controller = new AbortController();
        void reload(controller.signal)
            .catch((failure: Error) => {
                if (!controller.signal.aborted) setError(failure.message);
            })
            .finally(() => {
                if (!controller.signal.aborted) setLoading(false);
            });
        return () => controller.abort();
        // A fresh component is mounted for every new plan or selected assignment.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);
    const dirty = drafts.length > 0 || Object.keys(stockInputs).length > 0;
    useEffect(() => {
        if (!dirty) return;
        const warn = (event: BeforeUnloadEvent) => {
            event.preventDefault();
        };
        window.addEventListener('beforeunload', warn);
        return () => window.removeEventListener('beforeunload', warn);
    }, [dirty]);

    const stocks = (stockData?.stocks.data ?? []).filter(
        (stock) => stock.status !== 'cancelled',
    );
    const quantityWorkers = (stockData?.workers ?? []).filter((entry) =>
        stockData?.quantityWorkerIds.includes(entry.user_id),
    );
    const quantityBatch = weeklyQuantityBatch(
        quantityWorkers,
        stocks,
        stockInputs,
        stockData?.maxQuantity ?? 0,
    );
    const quantitiesFinalized =
        Object.keys(stockInputs).length === 0 &&
        quantityWorkers.every((entry) =>
            stocks.some(
                (stock) =>
                    stock.outside_worker_id === entry.user_id &&
                    stock.status === 'planned' &&
                    stock.item_count === 0,
            ),
        );
    const quantities = Object.fromEntries(
        stocks
            .filter(
                (stock) =>
                    context.workers.some(
                        (entry) => entry.user_id === stock.outside_worker_id,
                    ) ||
                    drafts.some((draft) =>
                        draft.worker_ids.includes(stock.outside_worker_id),
                    ),
            )
            .map((stock) => [stock.outside_worker_id, stock.planned_quantity]),
    );
    const coverage = routeCoverage(drafts, quantities);
    const displayPeriod = context.period
        ? inclusiveDeliveryWeek(context.period)
        : null;
    const current = drafts.find((draft) => draft.key === active);
    const names = new Map(
        stocks.map((stock) => [stock.outside_worker_id, stock.worker_name]),
    );
    const patch = (key: string, changes: Partial<RouteDraft>) =>
        setDrafts((items) =>
            items.map((entry) =>
                entry.key === key && !entry.saved_id && !entry.uncertain
                    ? { ...entry, ...changes }
                    : entry,
            ),
        );
    const close = () => {
        if (!busy) {
            if (dirty) setDiscard(true);
            else onClose();
        }
    };
    async function mutation<T>(
        url: string,
        payload: object,
        method: 'POST' | 'PATCH' = 'POST',
    ): Promise<T> {
        const { response, data } = await postAllocation<
            T & { message?: string; errors?: Record<string, string[]> }
        >(url, payload, method, { 'X-IOMDMS-Planning': 'guided' });
        if (!response.ok || !data)
            throw new Error(
                data?.errors
                    ? Object.values(data.errors).flat().join(' ')
                    : (data?.message ??
                          'The save could not be confirmed. Refresh before repeating this action.'),
            );
        return data;
    }
    async function finalizeQuantities() {
        if (
            working.current ||
            !stockData?.period ||
            !quantityBatch ||
            !quantityConfirmed
        )
            return;
        working.current = true;
        setBusy(true);
        setError('');
        try {
            await mutation(StockAssignmentController.finalizeQuantities.url(), {
                expected_week_start_date: stockData.period.start,
                confirmed: true,
                workers: quantityBatch,
            });
            setStockInputs({});
            setQuantityConfirmation(false);
            setQuantityConfirmed(false);
            setNotice('Quantities finalized for all eligible Workers.');
            await reload();
        } catch (failure) {
            setQuantityConfirmation(false);
            setQuantityConfirmed(false);
            setError((failure as Error).message);
            await reload().catch(() => {});
        } finally {
            working.current = false;
            setBusy(false);
        }
    }
    async function save() {
        if (working.current || !context.period) return;
        working.current = true;
        setBusy(true);
        setError('');
        try {
            await saveRoutePlan(
                drafts,
                async (draft) => {
                    let response: Response;
                    let data: {
                        assignment_id?: string;
                        errors?: Record<string, string[]>;
                        message?: string;
                    } | null;
                    try {
                        ({ response, data } = await postAllocation<{
                            assignment_id?: string;
                            errors?: Record<string, string[]>;
                            message?: string;
                        }>(
                            draft.assignment_id
                                ? update.url(draft.assignment_id)
                                : store.url(),
                            routeSavePayload(draft, context.period!.start),
                            draft.assignment_id ? 'PATCH' : 'POST',
                            { 'X-IOMDMS-Planning': 'guided' },
                        ));
                    } catch {
                        patch(draft.key, { uncertain: true });
                        throw new Error(
                            `${draft.route_name}: connection interrupted. Review Weekly Routes before retrying this route; its save outcome is unknown.`,
                        );
                    }
                    if (!response.ok || !data?.assignment_id) {
                        if (
                            response.status >= 500 ||
                            response.ok ||
                            response.type === 'opaqueredirect'
                        )
                            patch(draft.key, { uncertain: true });
                        throw new Error(
                            `${draft.route_name}: ${data?.errors ? Object.values(data.errors).flat().join(' ') : (data?.message ?? 'Save was not confirmed. Review the directory before retrying.')}`,
                        );
                    }
                    return data.assignment_id;
                },
                (key, id) =>
                    setDrafts((items) =>
                        items.map((entry) =>
                            entry.key === key
                                ? { ...entry, saved_id: id }
                                : entry,
                        ),
                    ),
            );
            toast.success(
                assignmentId
                    ? 'Proposed route updated.'
                    : 'Routes saved as Proposed. Approval remains a separate action.',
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
    const requiredWorkers = assignmentId
        ? (drafts[0]?.worker_ids ?? [])
        : context.workers.map((worker) => worker.user_id);
    const configured =
        drafts.length > 0 &&
        drafts.every(
            (draft) =>
                draft.route_name.trim() && draft.driver_id && draft.vehicle_id,
        ) &&
        new Set(drafts.map((draft) => draft.driver_id)).size ===
            drafts.length &&
        new Set(drafts.map((draft) => draft.vehicle_id)).size === drafts.length;
    const canSave =
        configured &&
        reviewReady &&
        !optimizing &&
        !busy &&
        drafts.every(
            (draft) =>
                draft.worker_ids.length > 0 &&
                draft.worker_ids.length <= 100 &&
                draft.worker_ids.every((id) =>
                    draft.stock_expected?.some(
                        (stock) => stock.outside_worker_id === id,
                    ),
                ) &&
                !draft.uncertain,
        ) &&
        requiredWorkers.every((id) => coverage.workers.includes(id)) &&
        coverage.workers.every((id) => requiredWorkers.includes(id));
    async function calculateRoutes() {
        if (
            !configured ||
            !context.period ||
            optimizationRequest.current ||
            drafts.some((draft) => draft.saved_id || draft.uncertain)
        )
            return;
        if (Date.now() < retryAt) {
            setError(
                'Routing quota cooldown is active. Please wait before retrying.',
            );
            return;
        }
        const controller = new AbortController();
        optimizationRequest.current = controller;
        setOptimizing(true);
        setReviewReady(false);
        setError('');
        setStep(2);
        try {
            const { response, data } = await postAllocation<{
                routes: {
                    key: string;
                    worker_ids: string[];
                    distance_km: number;
                    duration_seconds: number;
                    geometry: { type: string; coordinates: [number, number][] };
                }[];
                stock_expected: NonNullable<RouteDraft['stock_expected']>;
                note: string;
                message?: string;
                errors?: Record<string, string[]>;
            }>(
                optimizeWeekly.url(),
                {
                    expected_week_start_date: context.period.start,
                    worker_ids: requiredWorkers,
                    routes: drafts.map((draft) => ({
                        key: draft.key,
                        driver_id: draft.driver_id,
                        vehicle_id: draft.vehicle_id,
                    })),
                    ...(assignmentId
                        ? { editing_assignment_id: assignmentId }
                        : {}),
                },
                'POST',
                {},
                controller.signal,
            );
            if (controller.signal.aborted) return;
            if (response.status === 429)
                setRetryAt(
                    Date.now() +
                        Math.max(
                            1,
                            Number(response.headers.get('Retry-After')) || 60,
                        ) *
                            1000,
                );
            if (!response.ok || !data)
                throw new Error(
                    data?.errors
                        ? Object.values(data.errors).flat().join(' ')
                        : (data?.message ??
                              'Routing data is unavailable. Nothing was saved.'),
                );
            const ids = data.routes.flatMap((route) => route.worker_ids);
            if (
                data.routes.length !== drafts.length ||
                new Set(data.routes.map((route) => route.key)).size !==
                    drafts.length ||
                new Set(ids).size !== requiredWorkers.length ||
                ids.length !== requiredWorkers.length ||
                requiredWorkers.some((id) => !ids.includes(id)) ||
                data.routes.some(
                    (route) =>
                        !drafts.some((draft) => draft.key === route.key) ||
                        !route.worker_ids.length ||
                        !Number.isFinite(route.distance_km) ||
                        !Number.isFinite(route.duration_seconds),
                )
            )
                throw new Error(
                    'Incomplete routing suggestion. No routes were saved.',
                );
            setDrafts((items) =>
                items.map((draft) => ({
                    ...draft,
                    worker_ids: data.routes.find(
                        (route) => route.key === draft.key,
                    )!.worker_ids,
                    stock_expected: data.stock_expected,
                })),
            );
            setPreview(
                Object.fromEntries(
                    data.routes.map((route) => [
                        route.key,
                        {
                            ids: JSON.stringify(route.worker_ids),
                            geometry: route.geometry,
                            distance_km: route.distance_km,
                            duration_seconds: route.duration_seconds,
                        },
                    ]),
                ),
            );
            setActive(drafts[0].key);
            setReviewReady(true);
        } catch (failure) {
            if (!controller.signal.aborted)
                setError((failure as Error).message);
        } finally {
            if (optimizationRequest.current === controller) {
                optimizationRequest.current = null;
                setOptimizing(false);
            }
        }
    }
    return (
        <>
            <AccountPanel
                open
                onOpenChange={(open) => {
                    if (!open) close();
                }}
                title={
                    assignmentId
                        ? 'Edit Proposed Route'
                        : 'Plan Next Week’s NETs & Routes'
                }
                description="Plan stock quantities, arrange routes and assign Drivers. Save as Proposed before assigning individual NETs during approval."
                wide
                header={
                    <div className="space-y-3">
                        <div className="flex flex-col items-start gap-3 lg:flex-row lg:items-center">
                            {displayPeriod && (
                                <div className="inline-flex shrink-0 items-center gap-3 rounded-lg bg-brand-blue-light px-3 py-2 text-brand-blue">
                                    <CalendarDays
                                        aria-hidden="true"
                                        className="size-5 shrink-0"
                                    />
                                    <div className="space-y-0.5">
                                        <p className="text-xs text-ash-600">
                                            {assignmentId
                                                ? 'Delivery week'
                                                : 'Upcoming delivery week'}
                                        </p>
                                        <p className="text-sm font-medium">
                                            {[
                                                displayPeriod.start,
                                                displayPeriod.end,
                                            ]
                                                .map((date) =>
                                                    new Intl.DateTimeFormat(
                                                        'en-GB',
                                                        {
                                                            day: 'numeric',
                                                            month: 'short',
                                                            year: 'numeric',
                                                            timeZone: 'UTC',
                                                        },
                                                    ).format(
                                                        new Date(
                                                            `${date}T00:00:00Z`,
                                                        ),
                                                    ),
                                                )
                                                .join(' – ')}
                                        </p>
                                    </div>
                                </div>
                            )}
                            <ol
                                aria-label="Route planning progress"
                                className="flex min-w-0 flex-wrap items-center gap-x-2 gap-y-2 text-xs lg:flex-nowrap"
                            >
                                {steps.map((label, position) => (
                                    <li
                                        key={label}
                                        aria-label={label}
                                        aria-current={
                                            position === step
                                                ? 'step'
                                                : undefined
                                        }
                                        className={`flex max-w-full items-center gap-1.5 ${position === step ? 'text-brand-blue' : 'text-ash-500'}`}
                                    >
                                        {position > 0 && (
                                            <span
                                                aria-hidden="true"
                                                className="mr-0.5 h-px w-3 shrink-0 bg-ash-200"
                                            />
                                        )}
                                        <span
                                            className={`grid size-7 shrink-0 place-items-center rounded-md text-sm ${position === step ? 'bg-brand-blue text-white' : 'bg-ash-100 text-ash-500'}`}
                                        >
                                            {position + 1}
                                        </span>
                                        <span className="min-w-0 whitespace-normal lg:whitespace-nowrap">
                                            {label}
                                        </span>
                                    </li>
                                ))}
                            </ol>
                        </div>
                        <h2 className="text-lg font-semibold text-brand-blue">
                            {steps[step]}
                        </h2>
                    </div>
                }
                footer={
                    <>
                        <Button
                            variant="outline"
                            disabled={busy}
                            onClick={close}
                        >
                            Cancel
                        </Button>
                        {step > 0 && (
                            <Button
                                variant="outline"
                                disabled={
                                    busy ||
                                    optimizing ||
                                    drafts.some(
                                        (draft) =>
                                            draft.saved_id || draft.uncertain,
                                    )
                                }
                                onClick={() => {
                                    setStep(step - 1);
                                    if (
                                        !drafts.some(
                                            (draft) =>
                                                draft.saved_id ||
                                                draft.uncertain,
                                        )
                                    )
                                        setReviewReady(false);
                                }}
                            >
                                Back
                            </Button>
                        )}
                        {step < 2 ? (
                            <Button
                                disabled={
                                    loading ||
                                    busy ||
                                    (step === 0
                                        ? !context.canPlan ||
                                          (!assignmentId &&
                                              !quantitiesFinalized) ||
                                          context.workers.length === 0
                                        : !configured ||
                                          optimizing ||
                                          drafts.some(
                                              (draft) =>
                                                  draft.saved_id ||
                                                  draft.uncertain,
                                          ))
                                }
                                onClick={() => {
                                    setError('');
                                    if (step === 1) void calculateRoutes();
                                    else setStep(step + 1);
                                }}
                            >
                                Next
                            </Button>
                        ) : (
                            <Button
                                disabled={!canSave}
                                onClick={() => void save()}
                            >
                                {busy ? 'Saving…' : 'Save Proposed Routes'}
                            </Button>
                        )}
                    </>
                }
            >
                {loading && (
                    <p role="status">Loading authorized planning data…</p>
                )}
                {error && (
                    <p
                        role="alert"
                        className="rounded-lg bg-brand-red-light p-3 text-sm text-brand-red"
                    >
                        {error}
                        {drafts.some((draft) => draft.saved_id) &&
                            ' Saved routes remain saved; retry skips them.'}
                    </p>
                )}
                {notice && (
                    <p
                        role="status"
                        className="rounded-lg bg-green-50 p-3 text-sm text-green-800"
                    >
                        {notice}
                    </p>
                )}
                {!loading && step === 0 && (
                    <>
                        {!assignmentId && (
                            <section
                                aria-label="Stock quantities"
                                className="space-y-3"
                            >
                                {[...quantityWorkers]
                                    .sort((first, second) =>
                                        first.employee_code.localeCompare(
                                            second.employee_code,
                                            'en',
                                            { numeric: true },
                                        ),
                                    )
                                    .map((entry) => {
                                        const stock = stocks.find(
                                            (item) =>
                                                item.outside_worker_id ===
                                                entry.user_id,
                                        );
                                        const input = stockInputs[
                                            entry.user_id
                                        ] ?? {
                                            net: stock?.net_type_id ?? '',
                                            quantity: stock
                                                ? String(stock.planned_quantity)
                                                : '',
                                        };
                                        return (
                                            <StockQuantityRow
                                                key={entry.user_id}
                                                worker={entry}
                                                stock={stock}
                                                input={input}
                                                busy={busy}
                                                canPlan={Boolean(
                                                    stockData?.canPlan,
                                                )}
                                                maxQuantity={
                                                    stockData?.maxQuantity ?? 0
                                                }
                                                onChange={(value) =>
                                                    setStockInputs(
                                                        (inputs) => ({
                                                            ...inputs,
                                                            [entry.user_id]:
                                                                value,
                                                        }),
                                                    )
                                                }
                                            />
                                        );
                                    })}
                                {quantityWorkers.length > 0 && (
                                    <div className="flex justify-end">
                                        <Button
                                            disabled={
                                                busy ||
                                                !stockData?.canPlan ||
                                                !quantityBatch ||
                                                quantitiesFinalized
                                            }
                                            onClick={() => {
                                                setQuantityConfirmed(false);
                                                setQuantityConfirmation(true);
                                            }}
                                        >
                                            <Check
                                                aria-hidden="true"
                                                className="size-4"
                                            />
                                            {quantitiesFinalized
                                                ? 'Quantities Finalized'
                                                : 'Finalize Quantities'}
                                        </Button>
                                    </div>
                                )}
                                {quantityWorkers.length === 0 && (
                                    <p className="text-sm text-ash-600">
                                        No eligible Workers in your zone.
                                    </p>
                                )}
                            </section>
                        )}
                        {(assignmentId ||
                            stocks.some(
                                (stock) => stock.status !== 'planned',
                            )) && (
                            <div className="grid gap-3 sm:grid-cols-2">
                                {stocks
                                    .filter(
                                        (stock) =>
                                            assignmentId ||
                                            stock.status !== 'planned',
                                    )
                                    .map((stock) => (
                                        <article
                                            key={stock.stock_id}
                                            className="space-y-2 rounded-xl border border-ash-200 p-3"
                                        >
                                            <p className="font-semibold">
                                                {stock.worker_name}
                                            </p>
                                            <p className="text-sm">
                                                {stock.type_name} —{' '}
                                                {stock.planned_quantity} NETs
                                            </p>
                                            <p className="text-xs text-ash-600">
                                                {stock.status === 'planned'
                                                    ? 'Quantity planned · NETs not assigned'
                                                    : `${stock.item_count} numbered NETs · ${stock.status}`}
                                            </p>
                                        </article>
                                    ))}
                            </div>
                        )}
                        <Button
                            variant="outline"
                            disabled={busy}
                            onClick={() => {
                                setLoading(true);
                                void reload()
                                    .catch((failure: Error) =>
                                        setError(failure.message),
                                    )
                                    .finally(() => setLoading(false));
                            }}
                        >
                            Refresh Eligibility
                        </Button>
                    </>
                )}
                {!loading && step === 1 && (
                    <section
                        aria-label="Route configurations"
                        className="space-y-4"
                    >
                        <p className="text-sm text-ash-600">
                            {requiredWorkers.length} Workers ·{' '}
                            {Object.values(quantities).reduce(
                                (sum, value) => sum + value,
                                0,
                            )}{' '}
                            planned NETs · {drafts.length} routes
                        </p>
                        {drafts.map((draft, position) => (
                            <RouteConfigurationRow
                                key={draft.key}
                                draft={draft}
                                position={position}
                                drivers={context.drivers}
                                usedDrivers={drafts
                                    .filter((other) => other.key !== draft.key)
                                    .map((other) => other.driver_id)}
                                removable={!assignmentId}
                                onRemove={() => {
                                    setDrafts((items) =>
                                        items.filter(
                                            (item) => item.key !== draft.key,
                                        ),
                                    );
                                    setReviewReady(false);
                                }}
                                onChange={(changes) => {
                                    patch(draft.key, changes);
                                    setReviewReady(false);
                                }}
                            />
                        ))}

                        {!assignmentId && (
                            <Button
                                variant="outline"
                                disabled={
                                    busy ||
                                    drafts.length >= context.drivers.length ||
                                    drafts.length >= requiredWorkers.length ||
                                    drafts.some(
                                        (draft) =>
                                            draft.saved_id || draft.uncertain,
                                    )
                                }
                                onClick={() => {
                                    const key = crypto.randomUUID();
                                    const routeName =
                                        context.suggestedName.replace(
                                            /R(\d+)$/,
                                            (_, number: string) =>
                                                `R${String(Number(number) + drafts.length).padStart(2, '0')}`,
                                        );
                                    setDrafts((items) => [
                                        ...items,
                                        {
                                            key,
                                            route_name: routeName,
                                            name_automatic: true,
                                            worker_ids: [],
                                            driver_id: '',
                                        },
                                    ]);
                                    setActive(key);
                                    setReviewReady(false);
                                }}
                            >
                                <Plus className="size-4" />
                                Add Route
                            </Button>
                        )}
                    </section>
                )}
                {step === 2 && (
                    <div className="space-y-2">
                        {optimizing && (
                            <>
                                <p
                                    role="status"
                                    className="animate-pulse text-sm text-ash-600"
                                >
                                    Allocating Workers and calculating road
                                    routes…
                                </p>
                                <Button
                                    variant="outline"
                                    onClick={() => {
                                        optimizationRequest.current?.abort();
                                        optimizationRequest.current = null;
                                        setOptimizing(false);
                                        setReviewReady(false);
                                        setStep(1);
                                    }}
                                >
                                    Cancel Calculation
                                </Button>
                            </>
                        )}
                        {!optimizing && !reviewReady && (
                            <Button
                                variant="outline"
                                disabled={!configured || busy}
                                onClick={() => void calculateRoutes()}
                            >
                                Retry Optimization
                            </Button>
                        )}
                        {reviewReady && (
                            <section
                                aria-label="Routes overview"
                                className="space-y-3"
                            >
                                <h3 className="text-base font-semibold text-brand-blue">
                                    Routes Overview
                                </h3>
                                <div className="grid gap-3 sm:grid-cols-2">
                                    {drafts.map((draft) => {
                                        const driver = context.drivers.find(
                                            (entry) =>
                                                entry.user_id ===
                                                draft.driver_id,
                                        );
                                        const road = preview[draft.key];
                                        return (
                                            <article
                                                key={draft.key}
                                                className="space-y-1 rounded-lg border border-ash-200 p-3 text-sm"
                                            >
                                                <p className="font-semibold text-brand-blue">
                                                    {draft.route_name}
                                                    {draft.saved_id
                                                        ? ' · Saved as Proposed'
                                                        : draft.uncertain
                                                          ? ' · Save outcome unknown'
                                                          : ''}
                                                </p>
                                                <p>
                                                    {driver?.name} ·{' '}
                                                    {driver?.vehicle_number}
                                                </p>
                                                <p>
                                                    {draft.worker_ids.length}{' '}
                                                    stops ·{' '}
                                                    {draft.worker_ids.reduce(
                                                        (sum, id) =>
                                                            sum +
                                                            (quantities[id] ??
                                                                0),
                                                        0,
                                                    )}{' '}
                                                    planned NETs
                                                </p>
                                                <p className="text-ash-600">
                                                    {road?.ids ===
                                                    JSON.stringify(
                                                        draft.worker_ids,
                                                    )
                                                        ? `${road.distance_km.toFixed(2)} km · ${Math.ceil(road.duration_seconds / 60)} min`
                                                        : 'Road estimate recalculates in the route map below.'}
                                                </p>
                                            </article>
                                        );
                                    })}
                                </div>
                            </section>
                        )}
                        {reviewReady && (
                            <Button
                                disabled={
                                    busy ||
                                    optimizing ||
                                    drafts.some(
                                        (draft) =>
                                            draft.saved_id || draft.uncertain,
                                    )
                                }
                                onClick={() => void calculateRoutes()}
                            >
                                <RefreshCw
                                    aria-hidden="true"
                                    className="size-4"
                                />
                                Recalculate All Routes
                            </Button>
                        )}
                    </div>
                )}
                {!loading && step === 2 && reviewReady && (
                    <>
                        <div className="flex flex-wrap gap-2">
                            {drafts.map((draft) => (
                                <Button
                                    key={draft.key}
                                    className="max-w-full text-left whitespace-normal"
                                    variant={
                                        active === draft.key
                                            ? 'default'
                                            : 'outline'
                                    }
                                    onClick={() => {
                                        setActive(draft.key);
                                    }}
                                >
                                    {draft.route_name}
                                    {draft.saved_id ? ' · Saved' : ''}
                                </Button>
                            ))}
                        </div>
                        {current && (
                            <section className="grid items-start gap-4 rounded-xl border border-ash-200 p-4 md:grid-cols-[minmax(0,0.85fr)_minmax(0,1.15fr)]">
                                <div className="min-w-0 space-y-3">
                                    <div className="account-dialog-scroll max-h-[58dvh] overflow-y-auto overscroll-contain">
                                        <RouteWorkerSequence
                                            ids={current.worker_ids}
                                            names={names}
                                            quantities={quantities}
                                        />
                                    </div>
                                    {preview[current.key]?.ids ===
                                        JSON.stringify(current.worker_ids) && (
                                        <p className="text-sm text-ash-600">
                                            Road distance:{' '}
                                            {preview[
                                                current.key
                                            ].distance_km.toFixed(2)}{' '}
                                            km ·{' '}
                                            {Math.ceil(
                                                preview[current.key]
                                                    .duration_seconds / 60,
                                            )}{' '}
                                            min ·{' '}
                                            {current.worker_ids.reduce(
                                                (sum, id) =>
                                                    sum + (quantities[id] ?? 0),
                                                0,
                                            )}{' '}
                                            NETs
                                        </p>
                                    )}
                                </div>
                                <div className="min-w-0">
                                    {current.worker_ids.length > 0 && (
                                        <Suspense
                                            fallback={
                                                <p role="status">
                                                    Loading route map…
                                                </p>
                                            }
                                        >
                                            <RouteMap
                                                fixedView
                                                editingAssignmentId={
                                                    assignmentId
                                                }
                                                company={company}
                                                workers={context.workers.filter(
                                                    (worker) =>
                                                        current.worker_ids.includes(
                                                            worker.user_id,
                                                        ),
                                                )}
                                                selected={current.worker_ids}
                                                initialPreview={
                                                    preview[current.key]
                                                        ?.ids ===
                                                    JSON.stringify(
                                                        current.worker_ids,
                                                    )
                                                        ? preview[current.key]
                                                        : undefined
                                                }
                                            />
                                        </Suspense>
                                    )}
                                </div>
                            </section>
                        )}
                    </>
                )}
            </AccountPanel>
            <Dialog
                open={quantityConfirmation}
                onOpenChange={(open) => {
                    if (!busy) {
                        setQuantityConfirmation(open);
                        setQuantityConfirmed(false);
                    }
                }}
            >
                <DialogContent className="application-shell bg-white text-brand-blue">
                    <DialogHeader>
                        <DialogTitle>Finalize All Quantities?</DialogTitle>
                        <DialogDescription>
                            {quantityWorkers.length} Workers ·{' '}
                            {quantityBatch?.reduce(
                                (sum, entry) => sum + entry.planned_quantity,
                                0,
                            ) ?? 0}{' '}
                            NETs planned. No individual NETs will be generated.
                        </DialogDescription>
                    </DialogHeader>
                    <label className="flex items-center gap-3 rounded-lg border border-ash-200 p-3 text-sm">
                        <input
                            type="checkbox"
                            className="size-4 accent-green-600"
                            checked={quantityConfirmed}
                            disabled={busy}
                            onChange={(event) =>
                                setQuantityConfirmed(event.target.checked)
                            }
                        />
                        I confirm the NET types and quantities for all Workers.
                    </label>
                    <div className="flex justify-end gap-2">
                        <Button
                            variant="outline"
                            disabled={busy}
                            onClick={() => setQuantityConfirmation(false)}
                        >
                            Cancel
                        </Button>
                        <Button
                            disabled={
                                busy || !quantityConfirmed || !quantityBatch
                            }
                            onClick={() => void finalizeQuantities()}
                        >
                            <Check aria-hidden="true" className="size-4" />
                            {busy ? 'Finalizing…' : 'Confirm & Finalize'}
                        </Button>
                    </div>
                </DialogContent>
            </Dialog>
            <Dialog open={discard} onOpenChange={setDiscard}>
                <DialogContent className="application-shell bg-white text-brand-blue">
                    <DialogHeader>
                        <DialogTitle>Close this plan?</DialogTitle>
                        <DialogDescription>
                            Unsaved route drafts will be discarded. Any
                            quantities, NETs or routes already saved remain
                            saved.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="flex justify-end gap-2">
                        <Button
                            variant="outline"
                            onClick={() => setDiscard(false)}
                        >
                            Keep Planning
                        </Button>
                        <Button variant="destructive" onClick={onClose}>
                            Discard Unsaved Drafts
                        </Button>
                    </div>
                </DialogContent>
            </Dialog>
        </>
    );
}
