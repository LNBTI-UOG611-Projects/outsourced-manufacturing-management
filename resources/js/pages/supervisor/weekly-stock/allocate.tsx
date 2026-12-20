import { Head, Link, router } from '@inertiajs/react';
import { ArrowLeft, ClipboardCheck, Plus, Trash2 } from 'lucide-react';
import { useRef, useState } from 'react';
import StockAllocationAdvice from '@/components/manufacturing/stock-allocation-advice';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    accessMessage,
    formatValue,
    postAllocation,
    rateInMinorUnits,
    wholeQuantity,
    type AllocationErrors,
    type AllocationLine,
    type AllocationNetType,
    type AllocationResponse,
} from '@/lib/weekly-stock-allocation';
import { items } from '@/routes/supervisor/weekly-stock';
import {
    alternatives,
    store,
} from '@/routes/supervisor/weekly-stock/allocation';

type Props = {
    stock: {
        stock_id: string;
        outside_worker_id: string;
        worker_name: string;
        zone_name: string;
        week_start_date: string;
        planned_quantity: number;
        status: 'planned' | 'in_progress' | 'completed' | 'cancelled';
        item_count: number;
    };
    eligibility: { eligible: boolean; blocked: Record<string, string> };
    netTypes: AllocationNetType[];
    adviceNetTypes: Pick<AllocationNetType, 'net_type_id' | 'type_name'>[];
    availability: {
        weeklyMaximum: number | null;
        remainingOverall: number | null;
        used: number;
        restriction: string | null;
    };
    maxPlannedQuantity: number;
    backUrl: string;
    returnContext: {
        outside_worker_id?: string;
        week_start_date?: string;
        return_page?: string | number;
    };
};

type DraftLine = { key: number; netTypeId: string; input: string };
type Feedback = { message: string; refresh?: boolean; showItems?: boolean };

const dateFormat = new Intl.DateTimeFormat('en-GB', {
    dateStyle: 'medium',
    timeZone: 'UTC',
});

const statuses: Record<Props['stock']['status'], string> = {
    planned: 'Planned',
    in_progress: 'In progress',
    completed: 'Completed',
    cancelled: 'Cancelled',
};

function productionWeek(monday: string): string {
    const start = new Date(`${monday}T00:00:00Z`);
    const end = new Date(start);
    end.setUTCDate(end.getUTCDate() + 6);

    return `${dateFormat.format(start)} – ${dateFormat.format(end)}`;
}

export default function AllocateStockItems({
    stock,
    eligibility,
    netTypes,
    adviceNetTypes,
    availability,
    maxPlannedQuantity,
    backUrl,
    returnContext,
}: Props) {
    const [draft, setDraft] = useState<DraftLine[]>([
        { key: 0, netTypeId: '', input: '' },
    ]);
    const [errors, setErrors] = useState<AllocationErrors>({});
    const [feedback, setFeedback] = useState<Feedback | null>(null);
    const [confirming, setConfirming] = useState(false);
    const [pending, setPending] = useState(false);
    const nextKey = useRef(1);
    const submitting = useRef(false);

    const itemLink = items(stock.stock_id, { query: returnContext });
    const week = productionWeek(stock.week_start_date);
    const typeById = new Map(netTypes.map((type) => [type.net_type_id, type]));
    const selectedIds = new Set(draft.map((line) => line.netTypeId));
    const usableTypes = netTypes.filter((type) => type.remaining > 0);
    const dateOrLifecycleBlocked = [
        'stock',
        'week',
        'oversized_stock',
        'already_allocated',
    ].some((key) => key in eligibility.blocked);
    const lineStates = draft.map((line) => {
        const type = typeById.get(line.netTypeId);
        const quantity = wholeQuantity(line.input, maxPlannedQuantity);

        return {
            ...line,
            type,
            quantity,
            estimate:
                type && quantity !== null
                    ? rateInMinorUnits(type.unit_mfg_price) * BigInt(quantity)
                    : null,
        };
    });
    const selected = lineStates.reduce(
        (total, line) => total + (line.quantity ?? 0),
        0,
    );
    const remaining = stock.planned_quantity - selected;
    const estimate = lineStates.reduce(
        (total, line) => total + (line.estimate ?? 0n),
        0n,
    );
    const overallExceeded =
        availability.remainingOverall !== null &&
        selected > availability.remainingOverall;
    const requestLines: AllocationLine[] = lineStates.flatMap((line) =>
        line.type && line.quantity !== null
            ? [{ net_type_id: line.type.net_type_id, quantity: line.quantity }]
            : [],
    );
    const fullLines =
        remaining === 0 &&
        selected <= maxPlannedQuantity &&
        requestLines.length === draft.length &&
        new Set(requestLines.map((line) => line.net_type_id)).size ===
            draft.length
            ? requestLines
            : null;
    const withinTypeCapacity = lineStates.every(
        (line) =>
            line.type &&
            line.quantity !== null &&
            line.quantity <= line.type.remaining,
    );
    const canSubmit =
        eligibility.eligible &&
        fullLines !== null &&
        withinTypeCapacity &&
        !overallExceeded &&
        !feedback?.refresh &&
        !feedback?.showItems &&
        !pending;
    const generalErrors = Object.entries(errors).flatMap(([key, messages]) =>
        /^lines\.\d+|^(qualification|capacity)\./.test(key) ? [] : messages,
    );

    function updateLine(key: number, change: Partial<DraftLine>) {
        setDraft((lines) =>
            lines.map((line) =>
                line.key === key ? { ...line, ...change } : line,
            ),
        );
        setErrors({});
    }

    async function submit() {
        if (!canSubmit || !fullLines || submitting.current) return;
        submitting.current = true;
        setPending(true);
        setErrors({});
        setFeedback(null);
        try {
            const { response, data } = await postAllocation<AllocationResponse>(
                store.url(stock.stock_id, { query: returnContext }),
                {
                    expected: {
                        outside_worker_id: stock.outside_worker_id,
                        week_start_date: stock.week_start_date,
                        planned_quantity: stock.planned_quantity,
                    },
                    lines: fullLines,
                    expected_rates: Object.fromEntries(
                        fullLines.map(({ net_type_id }) => [
                            net_type_id,
                            typeById.get(net_type_id)?.unit_mfg_price,
                        ]),
                    ),
                },
            );
            if (
                response.status === 201 &&
                data?.status === 'allocated' &&
                data.itemsUrl
            ) {
                // Navigate via the known local route, whose filter context was validated on GET.
                setFeedback({
                    message: 'StockItems were allocated.',
                    showItems: true,
                });
                router.visit(itemLink);
                return;
            }
            if (
                response.status === 409 &&
                data?.status === 'already_allocated'
            ) {
                setFeedback({
                    message:
                        'This Stock already contains items. Open its existing StockItems.',
                    showItems: true,
                });
            } else if (
                response.status === 409 &&
                data?.status === 'stale_stock'
            ) {
                setFeedback({
                    message:
                        'The Weekly Stock header changed. Refresh to use its current worker, week and planned quantity.',
                    refresh: true,
                });
            } else if (
                response.status === 409 &&
                data?.status === 'stale_rates'
            ) {
                setFeedback({
                    message:
                        data.errors?.stale_rates?.[0] ??
                        'Manufacturing rates changed. Refresh and review the updated estimate.',
                    refresh: true,
                });
            } else if (response.status === 422 && data?.errors) {
                setErrors(data.errors);
                setFeedback({
                    message:
                        'Review the allocation errors. Your entries are still here.',
                    refresh: Object.keys(data.errors).some((key) =>
                        /^(qualification\.|capacity\.|availability|stock|oversized_stock|historical_commitments|lines$)/.test(
                            key,
                        ),
                    ),
                });
            } else if (response.status === 503) {
                setFeedback({
                    message:
                        data?.errors?.generation?.[0] ??
                        'StockItems could not be generated. Try again or contact an administrator.',
                });
            } else {
                setFeedback({
                    message:
                        accessMessage(response) ??
                        'The allocation result could not be confirmed. Refresh to check whether the Stock now has items.',
                    refresh: true,
                });
            }
        } catch {
            setFeedback({
                message:
                    'The connection was interrupted. Refresh to check whether the items were created before trying again.',
                refresh: true,
            });
        } finally {
            setPending(false);
            setConfirming(false);
            submitting.current = false;
        }
    }

    return (
        <div className="mx-auto max-w-6xl space-y-5">
            <Head title="Allocate StockItems" />
            <Button asChild variant="ghost" className="-ml-3">
                <Link href={backUrl}>
                    <ArrowLeft aria-hidden="true" /> Weekly Stock
                </Link>
            </Button>
            <header className="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h1 className="text-2xl font-bold tracking-tight text-brand-blue sm:text-3xl">
                        Allocate StockItems
                    </h1>
                    <p className="mt-1 text-sm text-muted-foreground">
                        {stock.worker_name} · {stock.zone_name} · {week}
                    </p>
                </div>
                <Badge variant="outline">{statuses[stock.status]}</Badge>
            </header>

            <dl
                className="grid grid-cols-2 gap-3 lg:grid-cols-4"
                aria-live="polite"
            >
                <Summary
                    label="Planned"
                    value={stock.planned_quantity.toLocaleString()}
                />
                <Summary label="Selected" value={selected.toLocaleString()} />
                <Summary
                    label={
                        remaining < 0 ? 'Over planned quantity' : 'Remaining'
                    }
                    value={Math.abs(remaining).toLocaleString()}
                    invalid={remaining < 0}
                />
                <Summary
                    label="Overall weekly limit"
                    value={
                        availability.restriction
                            ? 'Restricted'
                            : availability.remainingOverall === null
                              ? 'No approved limit'
                              : `${availability.remainingOverall.toLocaleString()} remaining`
                    }
                    invalid={overallExceeded}
                />
            </dl>
            {(availability.weeklyMaximum !== null ||
                availability.restriction) && (
                <p className="text-sm text-muted-foreground">
                    {availability.restriction ??
                        `Approved weekly maximum: ${availability.weeklyMaximum?.toLocaleString()} · ${availability.used.toLocaleString()} already allocated.`}
                </p>
            )}

            {Object.keys(eligibility.blocked).length > 0 && (
                <div
                    className="space-y-2 rounded-md border border-brand-red/25 bg-brand-red/5 p-3 text-sm"
                    role="status"
                >
                    {Object.values(eligibility.blocked).map((message) => (
                        <p key={message}>{message}</p>
                    ))}
                    {stock.item_count > 0 && (
                        <Button asChild size="sm" variant="outline">
                            <Link href={itemLink}>
                                View existing StockItems
                            </Link>
                        </Button>
                    )}
                </div>
            )}

            {feedback && (
                <div
                    className="space-y-2 rounded-md border border-brand-red/25 bg-brand-red/5 p-3 text-sm"
                    role="alert"
                >
                    <p>{feedback.message}</p>
                    {generalErrors.length > 0 && (
                        <ul className="list-disc space-y-1 pl-5">
                            {generalErrors.map((error) => (
                                <li key={error}>{error}</li>
                            ))}
                        </ul>
                    )}
                    {feedback.showItems && (
                        <Button asChild size="sm" variant="outline">
                            <Link href={itemLink}>
                                View existing StockItems
                            </Link>
                        </Button>
                    )}
                    {feedback.refresh && (
                        <Button
                            size="sm"
                            variant="outline"
                            onClick={() =>
                                router.reload({
                                    onSuccess: () => {
                                        setFeedback(null);
                                        setErrors({});
                                    },
                                })
                            }
                        >
                            Refresh allocation options
                        </Button>
                    )}
                </div>
            )}

            {!dateOrLifecycleBlocked && (
                <>
                    <section
                        aria-labelledby="allocation-lines"
                        className="space-y-3 rounded-lg border bg-card p-4"
                    >
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <h2
                                id="allocation-lines"
                                className="font-semibold text-brand-blue"
                            >
                                Allocation lines
                            </h2>
                            <Button
                                size="sm"
                                variant="outline"
                                disabled={
                                    pending ||
                                    draft.length >= usableTypes.length
                                }
                                onClick={() => {
                                    const key = nextKey.current++;
                                    setDraft((lines) => [
                                        ...lines,
                                        { key, netTypeId: '', input: '' },
                                    ]);
                                }}
                            >
                                <Plus aria-hidden="true" /> Add line
                            </Button>
                        </div>
                        {usableTypes.length === 0 ? (
                            <p className="py-2 text-sm text-muted-foreground">
                                No Active qualified Net Types have remaining
                                capacity for this worker.
                            </p>
                        ) : (
                            <div className="space-y-3">
                                {lineStates.map((line, index) => {
                                    const errorId = `allocation-line-${line.key}-error`;
                                    const inputError =
                                        line.input && line.quantity === null
                                            ? `Enter a whole quantity from 1 to ${maxPlannedQuantity.toLocaleString()}.`
                                            : line.type &&
                                                line.quantity !== null &&
                                                line.quantity >
                                                    line.type.remaining
                                              ? `Only ${line.type.remaining.toLocaleString()} items remain for this Net Type.`
                                              : '';
                                    const lineErrors = new Set([
                                        ...(errors[`lines.${index}`] ?? []),
                                        ...(errors[
                                            `lines.${index}.net_type_id`
                                        ] ?? []),
                                        ...(errors[`lines.${index}.quantity`] ??
                                            []),
                                        ...(errors[
                                            `expected_rates.${line.netTypeId}`
                                        ] ?? []),
                                        ...(errors[
                                            `qualification.${line.netTypeId}`
                                        ] ?? []),
                                        ...(errors[
                                            `capacity.${line.netTypeId}`
                                        ] ?? []),
                                        ...(inputError ? [inputError] : []),
                                    ]);
                                    return (
                                        <div
                                            key={line.key}
                                            className="space-y-3 rounded-md border p-3"
                                        >
                                            <div className="grid grid-cols-[minmax(0,1fr)_auto] items-end gap-3 xl:grid-cols-[minmax(0,1fr)_8rem_auto]">
                                                <div className="col-span-2 grid gap-1.5 xl:col-span-1">
                                                    <Label
                                                        htmlFor={`type-${line.key}`}
                                                    >
                                                        Net Type {index + 1}
                                                    </Label>
                                                    <select
                                                        id={`type-${line.key}`}
                                                        value={line.netTypeId}
                                                        disabled={pending}
                                                        aria-invalid={
                                                            lineErrors.size > 0
                                                        }
                                                        aria-describedby={
                                                            lineErrors.size
                                                                ? errorId
                                                                : undefined
                                                        }
                                                        className="h-9 w-full rounded-md border bg-card px-2 text-sm focus-visible:ring-2 focus-visible:ring-ring"
                                                        onChange={(event) =>
                                                            updateLine(
                                                                line.key,
                                                                {
                                                                    netTypeId:
                                                                        event
                                                                            .target
                                                                            .value,
                                                                },
                                                            )
                                                        }
                                                    >
                                                        <option value="">
                                                            Select a Net Type
                                                        </option>
                                                        {line.netTypeId &&
                                                            !line.type && (
                                                                <option
                                                                    value={
                                                                        line.netTypeId
                                                                    }
                                                                    disabled
                                                                >
                                                                    Previously
                                                                    selected
                                                                    type is
                                                                    unavailable
                                                                </option>
                                                            )}
                                                        {netTypes.map(
                                                            (type) => (
                                                                <option
                                                                    key={
                                                                        type.net_type_id
                                                                    }
                                                                    value={
                                                                        type.net_type_id
                                                                    }
                                                                    disabled={
                                                                        type.remaining ===
                                                                            0 ||
                                                                        (type.net_type_id !==
                                                                            line.netTypeId &&
                                                                            selectedIds.has(
                                                                                type.net_type_id,
                                                                            ))
                                                                    }
                                                                >
                                                                    {
                                                                        type.type_name
                                                                    }
                                                                    {type.remaining ===
                                                                    0
                                                                        ? ' · No remaining capacity'
                                                                        : ''}
                                                                </option>
                                                            ),
                                                        )}
                                                    </select>
                                                </div>
                                                <div className="grid gap-1.5">
                                                    <Label
                                                        htmlFor={`quantity-${line.key}`}
                                                    >
                                                        Quantity {index + 1}
                                                    </Label>
                                                    <Input
                                                        id={`quantity-${line.key}`}
                                                        inputMode="numeric"
                                                        value={line.input}
                                                        disabled={pending}
                                                        aria-invalid={
                                                            lineErrors.size > 0
                                                        }
                                                        aria-describedby={
                                                            lineErrors.size
                                                                ? errorId
                                                                : undefined
                                                        }
                                                        onChange={(event) =>
                                                            updateLine(
                                                                line.key,
                                                                {
                                                                    input: event
                                                                        .target
                                                                        .value,
                                                                },
                                                            )
                                                        }
                                                    />
                                                </div>
                                                <Button
                                                    size="icon"
                                                    variant="outline"
                                                    disabled={
                                                        pending ||
                                                        draft.length === 1
                                                    }
                                                    aria-label={`Remove allocation line ${index + 1}`}
                                                    onClick={() => {
                                                        setDraft((lines) =>
                                                            lines.filter(
                                                                (item) =>
                                                                    item.key !==
                                                                    line.key,
                                                            ),
                                                        );
                                                        setErrors({});
                                                    }}
                                                >
                                                    <Trash2 aria-hidden="true" />
                                                </Button>
                                            </div>
                                            {line.type && (
                                                <dl className="grid grid-cols-2 gap-2 text-xs text-muted-foreground md:grid-cols-3 xl:grid-cols-5">
                                                    <Metric
                                                        label="Current rate"
                                                        value={formatValue(
                                                            rateInMinorUnits(
                                                                line.type
                                                                    .unit_mfg_price,
                                                            ),
                                                        )}
                                                    />
                                                    <Metric
                                                        label="Weekly capacity"
                                                        value={line.type.weekly_capacity.toLocaleString()}
                                                    />
                                                    <Metric
                                                        label="Already allocated"
                                                        value={line.type.used.toLocaleString()}
                                                    />
                                                    <Metric
                                                        label="Remaining capacity"
                                                        value={line.type.remaining.toLocaleString()}
                                                    />
                                                    <Metric
                                                        label="Estimated line value"
                                                        value={
                                                            line.estimate ===
                                                            null
                                                                ? '—'
                                                                : formatValue(
                                                                      line.estimate,
                                                                  )
                                                        }
                                                    />
                                                </dl>
                                            )}
                                            {lineErrors.size > 0 && (
                                                <ul
                                                    id={errorId}
                                                    className="space-y-1 text-xs text-destructive"
                                                >
                                                    {[...lineErrors].map(
                                                        (error) => (
                                                            <li key={error}>
                                                                {error}
                                                            </li>
                                                        ),
                                                    )}
                                                </ul>
                                            )}
                                        </div>
                                    );
                                })}
                            </div>
                        )}
                    </section>

                    <div className="flex flex-wrap items-end justify-between gap-3 rounded-lg border bg-card p-4">
                        <div className="space-y-1">
                            <p className="text-sm font-semibold">
                                Estimated manufacturing value{' '}
                                <span className="ml-1 tabular-nums">
                                    {formatValue(estimate)}
                                </span>
                            </p>
                            <p className="text-xs text-muted-foreground">
                                Applied rates are captured from the current
                                catalogue when the allocation succeeds.
                            </p>
                            <p
                                className={`text-sm ${remaining < 0 || overallExceeded ? 'text-destructive' : 'text-muted-foreground'}`}
                            >
                                {overallExceeded
                                    ? 'The selected total exceeds the approved weekly limit.'
                                    : remaining < 0
                                      ? `Remove ${Math.abs(remaining).toLocaleString()} items to match the planned quantity.`
                                      : remaining > 0
                                        ? `Select ${remaining.toLocaleString()} more items to match the planned quantity.`
                                        : 'Selected quantity matches the plan.'}
                            </p>
                        </div>
                        <Dialog
                            open={confirming}
                            onOpenChange={(open) => {
                                if (!submitting.current) setConfirming(open);
                            }}
                        >
                            <DialogTrigger asChild>
                                <Button disabled={!canSubmit}>
                                    <ClipboardCheck aria-hidden="true" /> Review
                                    allocation
                                </Button>
                            </DialogTrigger>
                            <DialogContent
                                className="application-shell max-h-[90dvh] overflow-y-auto rounded-2xl border-0 bg-white p-6 text-soft-black shadow-2xl shadow-brand-blue/25 sm:max-w-lg"
                                overlayClassName="bg-brand-blue/45 backdrop-blur-sm"
                            >
                                <DialogHeader>
                                    <DialogTitle className="pr-8 text-xl text-brand-blue">
                                        Confirm allocation
                                    </DialogTitle>
                                    <DialogDescription>
                                        Successful allocation creates permanent
                                        numbered StockItems. This populated
                                        Stock can no longer be edited or
                                        cancelled.
                                    </DialogDescription>
                                </DialogHeader>
                                <dl className="grid grid-cols-2 gap-3 text-sm text-muted-foreground">
                                    <Metric
                                        label="Outside worker"
                                        value={stock.worker_name}
                                    />
                                    <Metric
                                        label="Production week"
                                        value={week}
                                    />
                                    <Metric
                                        label="Quantity and types"
                                        value={`${selected.toLocaleString()} items · ${requestLines.length} Net Types`}
                                    />
                                    <Metric
                                        label="Estimated value"
                                        value={formatValue(estimate)}
                                    />
                                </dl>
                                <DialogFooter>
                                    <DialogClose asChild>
                                        <Button
                                            variant="outline"
                                            disabled={pending}
                                        >
                                            Keep editing
                                        </Button>
                                    </DialogClose>
                                    <Button
                                        disabled={!canSubmit}
                                        onClick={() => void submit()}
                                    >
                                        {pending
                                            ? 'Allocating…'
                                            : 'Confirm allocation'}
                                    </Button>
                                </DialogFooter>
                            </DialogContent>
                        </Dialog>
                    </div>
                    <StockAllocationAdvice
                        key={JSON.stringify([stock.stock_id, adviceNetTypes])}
                        url={alternatives.url(stock.stock_id)}
                        backUrl={backUrl}
                        types={adviceNetTypes}
                        fullLines={fullLines}
                        maximum={Math.min(
                            stock.planned_quantity,
                            maxPlannedQuantity,
                        )}
                    />
                </>
            )}
        </div>
    );
}

function Summary({
    label,
    value,
    invalid = false,
}: {
    label: string;
    value: string;
    invalid?: boolean;
}) {
    return (
        <div className="min-w-0 rounded-lg border bg-card p-3">
            <dt className="text-xs text-muted-foreground">{label}</dt>
            <dd
                className={`mt-1 font-semibold tabular-nums ${invalid ? 'text-destructive' : ''}`}
            >
                {value}
            </dd>
        </div>
    );
}

function Metric({ label, value }: { label: string; value: string }) {
    return (
        <div className="min-w-0">
            <dt>{label}</dt>
            <dd className="font-semibold break-words text-card-foreground tabular-nums">
                {value}
            </dd>
        </div>
    );
}
