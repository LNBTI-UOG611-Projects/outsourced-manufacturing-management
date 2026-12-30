import { useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';
import { CalendarDays, Check, ChevronDown } from 'lucide-react';
import StockAssignmentController from '@/actions/App/Http/Controllers/Supervisor/StockAssignmentController';
import AccountPanel from '@/components/accounts/account-panel';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { StockQuantityRow } from '@/components/application/weekly-route-planner';
import { deliveryDate, inclusiveDeliveryWeek } from '@/lib/driver-handovers';
import { weeklyQuantityBatch } from '@/lib/weekly-route-plan';
import {
    postAllocation,
    weeklyStockEmptyMessage,
} from '@/lib/weekly-stock-allocation';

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

type Worker = {
    user_id: string;
    name: string;
    employee_code: string;
    capacity_percent: string;
    stock_id: string | null;
    nets: {
        net_type_id: string;
        type_name: string;
        weekly_capacity: number;
        remaining: number;
    }[];
};

type PlanningData = {
    quantityWorkerIds: string[];
    stocks: { data: Stock[]; last_page: number };
    workers: Worker[];
    period: { start: string; end: string } | null;
    canPlan: boolean;
    maxQuantity: number;
};

type Inputs = Record<string, { net: string; quantity: string }>;

async function readPlanningPage(
    page: number,
    signal: AbortSignal,
): Promise<PlanningData> {
    const response = await fetch(
        StockAssignmentController.index.url({
            query: { week: 'upcoming', page },
        }),
        {
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'X-IOMDMS-Planning': 'guided',
            },
            cache: 'no-store',
            signal,
        },
    );

    if (
        !response.ok ||
        !response.headers.get('content-type')?.includes('application/json')
    ) {
        throw new Error(
            'Could not load the authorized stock planning data. Refresh and check your session.',
        );
    }

    return (await response.json()) as PlanningData;
}

export default function WeeklyStocksPlanner({
    open,
    onClose,
    onSaved,
}: {
    open: boolean;
    onClose: () => void;
    onSaved: () => void;
}) {
    const [data, setData] = useState<PlanningData | null>(null);
    const [stocks, setStocks] = useState<Stock[]>([]);
    const [inputs, setInputs] = useState<Inputs>({});
    const [loading, setLoading] = useState(false);
    const [saving, setSaving] = useState(false);
    const [confirming, setConfirming] = useState(false);
    const [confirmed, setConfirmed] = useState(false);
    const [showUnavailable, setShowUnavailable] = useState(false);
    const [error, setError] = useState('');
    const busy = useRef(false);

    useEffect(() => {
        if (!open) {
            return;
        }

        const controller = new AbortController();
        setLoading(true);
        setError('');
        setData(null);
        setStocks([]);
        setInputs({});
        setShowUnavailable(false);

        void (async () => {
            try {
                const first = await readPlanningPage(1, controller.signal);
                if (first.stocks.last_page > 100) {
                    throw new Error(
                        'Too many stock plans to load safely. Narrow the Weekly Stocks page first.',
                    );
                }

                const pages = [first];
                for (let page = 2; page <= first.stocks.last_page; page += 1) {
                    pages.push(await readPlanningPage(page, controller.signal));
                }

                if (controller.signal.aborted) {
                    return;
                }

                const allStocks = pages.flatMap((entry) => entry.stocks.data);
                const workerIds = new Set(first.quantityWorkerIds);
                const rows = first.workers.filter((worker) =>
                    workerIds.has(worker.user_id),
                );
                const stockByWorker = new Map(
                    allStocks.map((stock) => [stock.outside_worker_id, stock]),
                );
                const initialInputs = Object.fromEntries(
                    rows.flatMap((worker) => {
                        const stock = stockByWorker.get(worker.user_id);
                        return stock?.status === 'planned' &&
                            stock.item_count === 0
                            ? [
                                  [
                                      worker.user_id,
                                      {
                                          net: stock.net_type_id,
                                          quantity: String(
                                              stock.planned_quantity,
                                          ),
                                      },
                                  ],
                              ]
                            : [];
                    }),
                ) as Inputs;

                setData(first);
                setStocks(allStocks);
                setInputs(initialInputs);
            } catch (failure) {
                if (!controller.signal.aborted) {
                    setError((failure as Error).message);
                }
            } finally {
                if (!controller.signal.aborted) {
                    setLoading(false);
                }
            }
        })();

        return () => controller.abort();
    }, [open]);

    const quantityWorkers = (data?.workers ?? []).filter((worker) =>
        data?.quantityWorkerIds.includes(worker.user_id),
    );
    const unavailableWorkers = (data?.workers ?? []).filter(
        (worker) => Number(worker.capacity_percent) === 0,
    );
    const emptyStateMessage = weeklyStockEmptyMessage(
        data?.quantityWorkerIds ?? [],
        data?.workers ?? [],
    );
    const batch = data
        ? weeklyQuantityBatch(quantityWorkers, stocks, inputs, data.maxQuantity)
        : null;
    const week = data?.period ? inclusiveDeliveryWeek(data.period) : null;

    async function saveProposedStocks() {
        if (busy.current || !data?.period || !data.canPlan || !batch) {
            return;
        }

        busy.current = true;
        setSaving(true);
        setError('');

        try {
            const { response, data: result } = await postAllocation<{
                stock_ids?: string[];
                message?: string;
                errors?: Record<string, string[]>;
            }>(
                StockAssignmentController.finalizeQuantities.url(),
                {
                    expected_week_start_date: data.period.start,
                    confirmed: true,
                    workers: batch,
                },
                'POST',
                { 'X-IOMDMS-Planning': 'guided' },
            );

            if (!response.ok || !result) {
                throw new Error(
                    result?.errors
                        ? Object.values(result.errors).flat().join(' ')
                        : (result?.message ??
                              'Stocks could not be saved. Review the quantities and try again.'),
                );
            }

            toast.success('Proposed stocks saved for the upcoming week.');
            setConfirming(false);
            setConfirmed(false);
            onSaved();
        } catch (failure) {
            setError((failure as Error).message);
            setConfirming(false);
        } finally {
            busy.current = false;
            setSaving(false);
        }
    }

    return (
        <>
            <AccountPanel
                open={open}
                onOpenChange={(nextOpen) => {
                    if (!nextOpen && !busy.current) {
                        onClose();
                    }
                }}
                title="Plan Upcoming Week Stocks"
                description="Assign proposed NET quantities to eligible Workers for the upcoming delivery week."
                wide
                header={
                    <div className="flex flex-wrap items-center gap-3">
                        <div className="inline-flex items-center gap-3 rounded-lg bg-brand-blue-light px-3 py-2 text-brand-blue">
                            <CalendarDays
                                aria-hidden="true"
                                className="size-5 shrink-0"
                            />
                            <div>
                                <p className="text-xs text-ash-600">
                                    Upcoming delivery week
                                </p>
                                <p className="text-sm font-medium">
                                    {week
                                        ? `${deliveryDate(week.start)} – ${deliveryDate(week.end)}`
                                        : 'Loading delivery week…'}
                                </p>
                            </div>
                        </div>
                        <h2 className="text-base font-semibold text-brand-blue">
                            Assign Quantities
                        </h2>
                    </div>
                }
                footer={
                    <>
                        <Button
                            variant="outline"
                            disabled={saving}
                            onClick={onClose}
                        >
                            Cancel
                        </Button>
                        <Button
                            disabled={
                                loading ||
                                saving ||
                                !data?.canPlan ||
                                quantityWorkers.length === 0 ||
                                !batch
                            }
                            onClick={() => {
                                setConfirmed(false);
                                setConfirming(true);
                            }}
                        >
                            <Check aria-hidden="true" className="size-4" />
                            {saving ? 'Saving…' : 'Save Proposed Stocks'}
                        </Button>
                    </>
                }
            >
                {!data?.canPlan && !loading && (
                    <p className="rounded-lg bg-amber-50 p-3 text-sm text-amber-800">
                        Your zone assignment must cover the upcoming delivery
                        week before stock quantities can be planned.
                    </p>
                )}
                {unavailableWorkers.length > 0 && (
                    <section className="rounded-lg bg-amber-50 text-sm text-amber-900">
                        <button
                            type="button"
                            aria-expanded={showUnavailable}
                            aria-controls="unavailable-week-workers"
                            onClick={() =>
                                setShowUnavailable((visible) => !visible)
                            }
                            className="flex w-full items-center justify-between gap-3 p-3 text-left font-medium"
                        >
                            <span>
                                {unavailableWorkers.length} Worker
                                {unavailableWorkers.length === 1
                                    ? ' is'
                                    : 's are'}{' '}
                                unavailable this week
                            </span>
                            <ChevronDown
                                aria-hidden="true"
                                className={`size-4 shrink-0 transition-transform ${showUnavailable ? 'rotate-180' : ''}`}
                            />
                        </button>
                        {showUnavailable && (
                            <ul
                                id="unavailable-week-workers"
                                className="grid gap-2 border-t border-amber-200 px-3 py-3 sm:grid-cols-2"
                            >
                                {unavailableWorkers.map((worker) => (
                                    <li
                                        key={worker.user_id}
                                        className="rounded-md bg-white/70 px-3 py-2"
                                    >
                                        <span className="font-medium">
                                            {worker.name}
                                        </span>
                                        <span className="ml-2 text-amber-800/80">
                                            {worker.employee_code}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </section>
                )}
                {error && (
                    <p
                        role="alert"
                        className="rounded-lg bg-red-50 p-3 text-sm text-brand-red"
                    >
                        {error}
                    </p>
                )}
                {loading ? (
                    <p
                        role="status"
                        className="py-8 text-center text-sm text-ash-500"
                    >
                        Loading eligible Workers…
                    </p>
                ) : quantityWorkers.length === 0 ? (
                    <p className="rounded-xl border border-ash-200 bg-ash-50 p-5 text-sm text-ash-600">
                        {emptyStateMessage}
                    </p>
                ) : (
                    <section
                        aria-label="Worker stock quantities"
                        className="grid gap-3 sm:grid-cols-2"
                    >
                        {quantityWorkers.map((worker) => {
                            const input = inputs[worker.user_id] ?? {
                                net: '',
                                quantity: '',
                            };
                            const stock = stocks.find(
                                (entry) =>
                                    entry.outside_worker_id === worker.user_id,
                            );

                            return (
                                <div key={worker.user_id} className="space-y-1">
                                    <StockQuantityRow
                                        worker={worker}
                                        stock={stock}
                                        input={input}
                                        busy={saving}
                                        canPlan={data?.canPlan ?? false}
                                        maxQuantity={data?.maxQuantity ?? 0}
                                        showCapacityAvailability
                                        onChange={(value) =>
                                            setInputs((current) => ({
                                                ...current,
                                                [worker.user_id]: value,
                                            }))
                                        }
                                    />
                                </div>
                            );
                        })}
                    </section>
                )}
            </AccountPanel>
            <Dialog
                open={confirming}
                onOpenChange={(nextOpen) => {
                    if (!saving) {
                        setConfirming(nextOpen);
                        setConfirmed(false);
                    }
                }}
            >
                <DialogContent className="application-shell bg-white text-brand-blue">
                    <DialogHeader>
                        <DialogTitle>Save Proposed Stocks?</DialogTitle>
                        <DialogDescription>
                            {quantityWorkers.length} Workers ·{' '}
                            {batch?.reduce(
                                (sum, entry) => sum + entry.planned_quantity,
                                0,
                            ) ?? 0}{' '}
                            NETs will be planned for {week?.start} – {week?.end}
                            . No individual NETs will be generated.
                        </DialogDescription>
                    </DialogHeader>
                    <label className="flex items-center gap-3 rounded-lg border border-ash-200 p-3 text-sm">
                        <input
                            type="checkbox"
                            className="size-4 accent-green-600"
                            checked={confirmed}
                            disabled={saving}
                            onChange={(event) =>
                                setConfirmed(event.target.checked)
                            }
                        />
                        I confirm these Worker NET types and quantities.
                    </label>
                    <div className="flex justify-end gap-2">
                        <Button
                            variant="outline"
                            disabled={saving}
                            onClick={() => setConfirming(false)}
                        >
                            Cancel
                        </Button>
                        <Button
                            disabled={!confirmed || saving || !batch}
                            onClick={() => void saveProposedStocks()}
                        >
                            <Check aria-hidden="true" className="size-4" />
                            {saving ? 'Saving…' : 'Confirm & Save'}
                        </Button>
                    </div>
                </DialogContent>
            </Dialog>
        </>
    );
}
