import { Head, Link, useForm } from '@inertiajs/react';
import { ClipboardCheck, Flag, PackageCheck } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import {
    collect,
    deliver,
    index as driverIndex,
    visit,
} from '@/routes/driver/stock-route';
import { index as managerIndex } from '@/routes/manager/stock-dispatch';
import { index as managerHistory } from '@/routes/manager/stock-history';
import { show as managerDetail } from '@/routes/manager/production-items';
import { show as supervisorDetail } from '@/routes/supervisor/production-items';
import { index as supervisorHistory } from '@/routes/supervisor/stock-history';
import {
    authorizeCollection,
    index as supervisorIndex,
    receive,
    resume,
    store,
} from '@/routes/supervisor/stock-dispatch';

type VisitAction = 'arrive' | 'depart' | 'skip';
type Outcome = 'transferred' | 'not_transferred';
type TransferKind =
    | 'dispatch'
    | 'delivery'
    | 'collection'
    | 'receipt'
    | 'continuation';
const transferLabels: Record<TransferKind, string> = {
    dispatch: 'Offer stock to Driver',
    delivery: 'Offer stock to Worker',
    collection: 'Collect stock',
    receipt: 'Receive stock',
    continuation: 'Dispatch for continuation',
};
const handoverLabels: Record<string, string> = {
    company_to_driver: 'Company dispatch',
    driver_to_worker: 'Worker delivery',
    worker_to_driver: 'Worker collection',
    driver_to_company: 'Company receipt',
};
const windowLabels: Record<string, string> = {
    upcoming: 'Collection opens after the production week',
    due: 'Collection due today',
    overdue: 'Overdue collection for any nets still with the Worker',
    early: 'Early collection authorized for this assignment today',
    extended: 'Manufacturing extension in effect',
};
type Assignment = {
    assign_id: string;
    route_name: string;
    schedule_date: string;
    status: string;
    driver_name: string;
};
type Stop = {
    stop_id: string;
    visit_id: string | null;
    stop_sequence: number | null;
    worker_name: string;
    status: 'pending' | 'arrived' | 'completed' | 'skipped';
};
type Batch = { stock_id: string; worker_name: string; week_start_date: string };
export type Net = {
    item_id: string;
    net: string;
    type: string;
    custody: string;
    eligible: boolean;
    status: string;
    progress: number;
    classification: string | null;
    last_collection_outcome: string | null;
    operations: Partial<Record<TransferKind, string>>;
};
type Page<T> = {
    data: T[];
    prev_page_url: string | null;
    next_page_url: string | null;
};
export type DistributionWorkspaceProps = {
    assignments: Assignment[];
    assignment: Assignment | null;
    enabled: boolean;
    active?: boolean;
    window?: string | null;
    next?: string | null;
    stops?: Stop[];
    batches?: Page<Batch>;
    selected?: Batch | null;
    items?: Page<Net> | null;
    selectedStop?: Stop | null;
    recent?: {
        handover_id: string;
        type: string;
        status: string;
        handover_date: string;
    }[];
    outstanding?: number;
    heldBatches?: Record<
        string,
        {
            count: number;
            week: string;
            examples: string[];
            categories?: Record<string, number>;
        }
    >;
};

const actions: Record<VisitAction, string> = {
    arrive: 'Record arrival',
    depart: 'Complete visit',
    skip: 'Skip stop',
};
const dateTime = new Intl.DateTimeFormat('en-GB', {
    dateStyle: 'medium',
    timeStyle: 'short',
    timeZone: 'Asia/Colombo',
});
const formatTime = (value: string) =>
    dateTime.format(
        new Date(value.replace(' ', 'T').replace(/([+-]\d\d)$/, '$1:00')),
    );
const alertStyle =
    'space-y-1 rounded-lg border border-brand-red/40 bg-brand-red-light p-3 text-sm text-brand-red';
const dialogStyle =
    'application-shell max-h-[88dvh] overflow-y-auto rounded-xl bg-white text-soft-black';
const textareaStyle =
    'min-h-20 w-full rounded-lg border border-ash-300 bg-white p-2';

function Alerts({
    errors,
    network = false,
}: {
    errors: Record<string, string>;
    network?: boolean;
}) {
    const messages = Object.values(errors);
    return (
        (messages.length > 0 || network) && (
            <div role="alert" className={alertStyle}>
                {messages.map((message) => (
                    <p key={message}>{message}</p>
                ))}
                {network && (
                    <p>
                        The response did not arrive. Retry this same submission
                        to check whether it was saved.
                    </p>
                )}
            </div>
        )
    );
}

export function VisitDialog({
    assignment,
    stock,
    stop,
    action,
    onClose,
    navigation,
}: {
    assignment: string;
    stock?: string;
    stop: Stop;
    action: VisitAction;
    onClose: () => void;
    navigation?: Record<string, string>;
}) {
    const form = useForm({ confirmed: true, reason: '' });
    const [network, setNetwork] = useState(false);
    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        form.post(
            visit.url(
                { assignmentId: assignment, stopId: stop.stop_id, action },
                { query: { stock, ...navigation } },
            ),
            {
                preserveScroll: true,
                onSuccess: onClose,
                onNetworkError: () => {
                    setNetwork(true);
                    return false;
                },
            },
        );
    }
    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open && !form.processing && !network) onClose();
            }}
        >
            <DialogContent
                className={dialogStyle}
                overlayClassName="bg-brand-blue/45 backdrop-blur-sm"
            >
                <DialogHeader>
                    <DialogTitle className="text-brand-blue">
                        {actions[action]}
                    </DialogTitle>
                    <DialogDescription>
                        {stop.worker_name}.{' '}
                        {action === 'arrive'
                            ? 'Confirm that you are physically at this stop.'
                            : action === 'depart'
                              ? 'Confirm you are leaving. Stock retained by you stays in your custody.'
                              : 'Confirm this stop was not visited.'}
                    </DialogDescription>
                </DialogHeader>
                <form className="space-y-3" onSubmit={submit}>
                    <Alerts errors={form.errors} network={network} />
                    {action !== 'arrive' && (
                        <div className="space-y-1">
                            <Label htmlFor="visit-reason">
                                {action === 'skip'
                                    ? 'Reason for skipping'
                                    : 'Reason if no handover was attempted'}
                            </Label>
                            <textarea
                                className={textareaStyle}
                                id="visit-reason"
                                required={action === 'skip'}
                                maxLength={2000}
                                value={form.data.reason}
                                readOnly={network}
                                onChange={(event) =>
                                    form.setData('reason', event.target.value)
                                }
                            />
                        </div>
                    )}
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="destructive"
                            onClick={onClose}
                            className="bg-brand-red text-white hover:bg-brand-red-hover hover:text-white dark:hover:bg-brand-red-hover"
                            disabled={form.processing || network}
                        >
                            Cancel
                        </Button>
                        <Button type="submit" disabled={form.processing}>
                            {form.processing
                                ? 'Saving…'
                                : network
                                  ? 'Retry submission'
                                  : 'Confirm'}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

export function Transfer({
    kind,
    assignment,
    stock,
    items,
    visitId,
    itemHistory,
    navigation,
    onSuccess,
}: {
    kind: TransferKind | null;
    assignment: string;
    stock: string;
    items: Net[];
    visitId: string | null;
    itemHistory?: (item: string) => string;
    navigation?: Record<string, string>;
    onSuccess?: () => void;
}) {
    const [outcomes, setOutcomes] = useState<Record<string, Outcome | ''>>({});
    const [open, setOpen] = useState(false);
    const [network, setNetwork] = useState(false);
    const form = useForm({
        submission_id: '',
        stock_id: stock,
        confirmed: true,
        items: [] as { item_id: string; outcome: Outcome }[],
        reason: '',
    });
    const lines = items.flatMap((item) => {
        const outcome = outcomes[item.item_id];
        return outcome && item.eligible
            ? [{ item_id: item.item_id, outcome }]
            : [];
    });
    const attempted = lines.length;
    const successful = lines.filter(
        (line) => line.outcome === 'transferred',
    ).length;
    const label = kind ?? 'transfer';
    const receiverVerified =
        kind === 'dispatch' || kind === 'delivery' || kind === 'continuation';
    const reasonRequired =
        !receiverVerified &&
        (successful !== attempted ||
            (kind === 'receipt' &&
                lines.some((line) => {
                    const classification = items.find(
                        (item) => item.item_id === line.item_id,
                    )?.operations.receipt;
                    return (
                        classification === 'unused_stock' ||
                        classification === 'undelivered_continuation'
                    );
                })));

    function confirm() {
        form.clearErrors();
        form.setData({
            ...form.data,
            submission_id: crypto.randomUUID(),
            items: lines,
            reason: '',
        });
        setOpen(true);
    }
    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (
            !kind ||
            ((kind === 'delivery' || kind === 'collection') && !visitId)
        )
            return;
        const visitArgs = { assignmentId: assignment, visitId: visitId ?? '' };
        const href = {
            dispatch: () => store.url(assignment),
            delivery: () => deliver.url(visitArgs),
            collection: () => collect.url(visitArgs),
            receipt: () => receive.url(assignment),
            continuation: () => resume.url(assignment),
        }[kind]();
        const target = navigation
            ? `${href}?${new URLSearchParams(navigation)}`
            : href;
        form.post(target, {
            preserveScroll: true,
            onSuccess: () => {
                setOutcomes({});
                setOpen(false);
                setNetwork(false);
                onSuccess?.();
            },
            onNetworkError: () => {
                setNetwork(true);
                return false;
            },
        });
    }
    return (
        <>
            <ul className="space-y-2">
                {items.map((item) => (
                    <li
                        key={item.item_id}
                        className="grid min-w-0 gap-2 rounded-lg border bg-white p-3 sm:grid-cols-[1fr_auto]"
                    >
                        <div>
                            <p className="font-semibold break-words text-brand-blue">
                                {itemHistory ? (
                                    <Link
                                        className="underline"
                                        aria-label={
                                            'View custody history for ' +
                                            item.net
                                        }
                                        href={itemHistory(item.item_id)}
                                    >
                                        {item.net}
                                    </Link>
                                ) : (
                                    item.net
                                )}
                            </p>
                            <p className="text-sm text-muted-foreground">
                                {item.type} · {item.custody}
                            </p>
                            <p className="text-sm capitalize">
                                {item.status.replaceAll('_', ' ')} ·{' '}
                                {item.progress}%
                                {((kind && item.operations[kind]) ||
                                    item.classification) &&
                                    ' · ' +
                                        (
                                            (kind && item.operations[kind]) ||
                                            item.classification
                                        )?.replaceAll('_', ' ')}
                            </p>
                        </div>
                        {kind === 'collection' &&
                            item.custody === 'With worker' && (
                                <p className="text-sm text-muted-foreground sm:col-span-2">
                                    {item.last_collection_outcome ===
                                    'not_transferred'
                                        ? 'Last collection attempt unsuccessful'
                                        : 'Collection unattempted'}
                                </p>
                            )}
                        {item.eligible && (
                            <label className="grid gap-1 text-xs">
                                <span className="sr-only">
                                    Outcome for {item.net}
                                </span>
                                <select
                                    className="min-h-11 w-full rounded-md border bg-white px-2 text-sm"
                                    value={outcomes[item.item_id] ?? ''}
                                    onChange={(event) =>
                                        setOutcomes({
                                            ...outcomes,
                                            [item.item_id]: event.target
                                                .value as Outcome | '',
                                        })
                                    }
                                >
                                    <option value="">Not attempted</option>
                                    <option value="transferred">
                                        {receiverVerified
                                            ? 'Offer this NET'
                                            : 'Transferred'}
                                    </option>
                                    <option value="not_transferred">
                                        {receiverVerified
                                            ? 'Do not offer'
                                            : 'Not transferred'}
                                    </option>
                                </select>
                            </label>
                        )}
                    </li>
                ))}
            </ul>
            {items.some((item) => item.eligible) && (
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <p className="text-sm">{attempted} selected on this page</p>
                    <Button onClick={confirm} disabled={attempted === 0}>
                        Review {label}
                    </Button>
                </div>
            )}
            <Dialog
                open={open}
                onOpenChange={(value) => {
                    if (!form.processing && !network) setOpen(value);
                }}
            >
                <DialogContent
                    className={dialogStyle}
                    overlayClassName="bg-brand-blue/45 backdrop-blur-sm"
                >
                    <DialogHeader>
                        <DialogTitle className="text-brand-blue">
                            Confirm {label}
                        </DialogTitle>
                        <DialogDescription>
                            {receiverVerified
                                ? `${successful} NETs will be offered. Custody stays with the sender until the receiver independently verifies receipt.`
                                : `${successful} transferred; ${attempted - successful} not transferred. Confirm the physical recipient received each transferred NET.`}
                        </DialogDescription>
                    </DialogHeader>
                    <form className="space-y-3" onSubmit={submit}>
                        <Alerts errors={form.errors} network={network} />
                        {reasonRequired && (
                            <div className="space-y-1">
                                <Label htmlFor="handover-reason">
                                    Operational reason
                                </Label>
                                <textarea
                                    className={textareaStyle}
                                    id="handover-reason"
                                    required
                                    maxLength={2000}
                                    readOnly={network}
                                    value={form.data.reason}
                                    onChange={(event) =>
                                        form.setData(
                                            'reason',
                                            event.target.value,
                                        )
                                    }
                                />
                            </div>
                        )}
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="destructive"
                                onClick={() => setOpen(false)}
                                className="bg-brand-red text-white hover:bg-brand-red-hover hover:text-white dark:hover:bg-brand-red-hover"
                                disabled={form.processing || network}
                            >
                                Cancel
                            </Button>
                            <Button type="submit" disabled={form.processing}>
                                {form.processing
                                    ? 'Saving…'
                                    : network
                                      ? 'Retry submission'
                                      : 'Confirm ' + label}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </>
    );
}

function CollectionException({
    assignment,
    stock,
}: {
    assignment: string;
    stock: string;
}) {
    const form = useForm({
        stock_id: stock,
        confirmed: true,
        kind: 'early',
        until: '',
        reason: '',
    });

    return (
        <details className="rounded-lg border bg-white p-3">
            <summary className="cursor-pointer font-medium text-brand-blue">
                Authorize a collection exception
            </summary>
            <form
                className="mt-3 space-y-3"
                onSubmit={(event) => {
                    event.preventDefault();
                    form.post(authorizeCollection.url(assignment), {
                        preserveScroll: true,
                        onSuccess: () => form.reset(),
                    });
                }}
            >
                <Alerts errors={form.errors} />
                <label className="grid gap-1">
                    Exception
                    <select
                        className="min-h-11 rounded-md border bg-white px-2"
                        value={form.data.kind}
                        onChange={(event) =>
                            form.setData({
                                ...form.data,
                                kind: event.target.value,
                                until: '',
                            })
                        }
                    >
                        <option value="early">
                            Allow early collection on this assignment today
                        </option>
                        <option value="extension">
                            Extend manufacturing through a review date
                        </option>
                    </select>
                </label>
                {form.data.kind === 'extension' && (
                    <label className="grid gap-1">
                        Review date
                        <input
                            type="date"
                            required
                            className="min-h-11 rounded-md border bg-white px-2"
                            value={form.data.until}
                            onChange={(event) =>
                                form.setData('until', event.target.value)
                            }
                        />
                    </label>
                )}
                <label className="grid gap-1">
                    Operational reason
                    <textarea
                        required
                        maxLength={2000}
                        className={textareaStyle}
                        value={form.data.reason}
                        onChange={(event) =>
                            form.setData('reason', event.target.value)
                        }
                    />
                </label>
                <Button type="submit" disabled={form.processing}>
                    Authorize exception
                </Button>
            </form>
        </details>
    );
}

function Pager({ page, label }: { page: Page<unknown>; label: string }) {
    return (
        <nav className="flex flex-wrap gap-2" aria-label={label}>
            {page.prev_page_url && (
                <Button asChild variant="outline">
                    <Link preserveScroll href={page.prev_page_url}>
                        Previous page
                    </Link>
                </Button>
            )}
            {page.next_page_url && (
                <Button asChild variant="outline">
                    <Link preserveScroll href={page.next_page_url}>
                        Next page
                    </Link>
                </Button>
            )}
        </nav>
    );
}

export default function DistributionWorkspace({
    mode,
    assignments,
    assignment,
    enabled,
    active,
    window,
    next,
    stops = [],
    batches,
    selected,
    items,
    selectedStop,
    recent = [],
    outstanding = 0,
    heldBatches = {},
}: DistributionWorkspaceProps & { mode: 'manager' | 'supervisor' | 'driver' }) {
    const [operation, setOperation] = useState<{
        stop: Stop;
        action: VisitAction;
    } | null>(null);
    const kinds: TransferKind[] =
        mode === 'supervisor'
            ? ['dispatch', 'receipt', 'continuation']
            : mode === 'driver'
              ? ['delivery', 'collection']
              : [];
    const [selectedKind, setSelectedKind] = useState<TransferKind | null>(null);
    const kind =
        selectedKind && kinds.includes(selectedKind)
            ? selectedKind
            : (kinds[0] ?? null);
    const views = {
        manager: { index: managerIndex, title: 'Stock distribution' },
        supervisor: { index: supervisorIndex, title: 'Stock dispatch' },
        driver: { index: driverIndex, title: 'Route and handovers' },
    };
    const { index, title } = views[mode];
    const history =
        mode === 'driver'
            ? null
            : mode === 'manager'
              ? managerHistory
              : supervisorHistory;
    const detail = mode === 'manager' ? managerDetail : supervisorDetail;

    return (
        <main className="mx-auto max-w-5xl space-y-5">
            <Head title={title} />
            <h1 className="text-2xl font-bold text-brand-blue">{title}</h1>
            {!enabled && (
                <p className={alertStyle}>
                    {mode === 'manager'
                        ? 'Read-only distribution monitoring.'
                        : 'This workspace is read-only. Handover changes are unavailable here.'}
                </p>
            )}
            {assignments.length > 0 && (
                <nav
                    aria-label="Route assignments"
                    className="flex flex-wrap gap-2"
                >
                    {assignments.map((entry) => (
                        <Button
                            key={entry.assign_id}
                            asChild
                            size="sm"
                            variant={
                                entry.assign_id === assignment?.assign_id
                                    ? 'default'
                                    : 'outline'
                            }
                        >
                            <Link
                                href={index({
                                    query: { assignment: entry.assign_id },
                                })}
                            >
                                {entry.route_name} · {entry.schedule_date} ·{' '}
                                {entry.driver_name}
                            </Link>
                        </Button>
                    ))}
                </nav>
            )}
            {!assignment ? (
                <p className="rounded-lg border bg-white p-3">
                    {mode === 'supervisor'
                        ? 'No dispatchable journey for your zone on the current Sri Lanka business date.'
                        : 'No active journey for the current Sri Lanka business date.'}
                </p>
            ) : (
                <>
                    <section className="space-y-2 rounded-xl border bg-white p-3">
                        <h2 className="text-lg font-semibold text-brand-blue">
                            {assignment.route_name}
                        </h2>
                        <p className="text-sm">
                            {assignment.schedule_date} ·{' '}
                            {assignment.driver_name}
                        </p>
                        {history && (
                            <Link
                                className="text-sm text-brand-blue underline"
                                href={history.url({
                                    query: { assignment: assignment.assign_id },
                                })}
                            >
                                View assignment history
                            </Link>
                        )}
                        {!active && (
                            <p className={alertStyle}>
                                This assignment is historical or does not have a
                                valid active journey.
                            </p>
                        )}
                        <p className="font-semibold">
                            Outstanding custody · {outstanding}
                        </p>
                        {Object.entries(heldBatches).map(([stock, entry]) => (
                            <p key={stock} className="text-sm">
                                <Link
                                    className="text-brand-blue underline"
                                    href={index({
                                        query: {
                                            assignment: assignment.assign_id,
                                            stock,
                                        },
                                    })}
                                >
                                    {entry.week} · {entry.count} held
                                </Link>
                                {' · '}
                                {entry.examples.join(', ')}
                                {entry.categories &&
                                    ' · ' +
                                        Object.entries(entry.categories)
                                            .map(
                                                ([category, count]) =>
                                                    category + ': ' + count,
                                            )
                                            .join(', ')}
                                {history && (
                                    <>
                                        {' · '}
                                        <Link
                                            className="text-brand-blue underline"
                                            href={history.url({
                                                query: {
                                                    stock,
                                                    assignment:
                                                        assignment.assign_id,
                                                },
                                            })}
                                        >
                                            Custody history
                                        </Link>
                                    </>
                                )}
                            </p>
                        ))}
                    </section>
                    <section
                        className="space-y-2"
                        aria-labelledby="route-stops"
                    >
                        <h2
                            id="route-stops"
                            className="font-semibold text-brand-blue"
                        >
                            Approved stops
                        </h2>
                        <ol className="space-y-2">
                            {stops.map((stop) => (
                                <li
                                    key={stop.stop_id}
                                    className="flex flex-wrap items-center justify-between gap-2 rounded-lg border bg-white p-3"
                                >
                                    <div className="min-w-0">
                                        <p className="font-medium">
                                            {stop.stop_sequence ?? '—'}.{' '}
                                            {stop.worker_name}
                                        </p>
                                        <p className="text-sm text-muted-foreground capitalize">
                                            {stop.status}
                                            {next === stop.stop_id
                                                ? ' · Current stop'
                                                : ''}
                                        </p>
                                    </div>
                                    {mode === 'driver' &&
                                        enabled &&
                                        active &&
                                        stop.stop_id === next && (
                                            <div className="flex flex-wrap gap-2">
                                                {stop.status === 'pending' && (
                                                    <>
                                                        <Button
                                                            onClick={() =>
                                                                setOperation({
                                                                    stop,
                                                                    action: 'arrive',
                                                                })
                                                            }
                                                        >
                                                            <ClipboardCheck aria-hidden="true" />{' '}
                                                            Record arrival
                                                        </Button>
                                                        <Button
                                                            variant="outline"
                                                            onClick={() =>
                                                                setOperation({
                                                                    stop,
                                                                    action: 'skip',
                                                                })
                                                            }
                                                        >
                                                            <Flag aria-hidden="true" />{' '}
                                                            Skip stop
                                                        </Button>
                                                    </>
                                                )}
                                                {stop.status === 'arrived' && (
                                                    <Button
                                                        variant="outline"
                                                        onClick={() =>
                                                            setOperation({
                                                                stop,
                                                                action: 'depart',
                                                            })
                                                        }
                                                    >
                                                        Complete visit
                                                    </Button>
                                                )}
                                            </div>
                                        )}
                                </li>
                            ))}
                        </ol>
                    </section>
                    <section
                        id="stock-batches"
                        className="scroll-mt-6 space-y-2"
                        aria-labelledby="stock-batches-heading"
                    >
                        <h2
                            id="stock-batches-heading"
                            className="flex items-center gap-2 font-semibold text-brand-blue"
                        >
                            <PackageCheck
                                aria-hidden="true"
                                className="size-4"
                            />{' '}
                            Stock by worker and week
                        </h2>
                        {batches?.data.length === 0 && (
                            <p className="text-sm text-muted-foreground">
                                There are no allocated batches for this route.
                            </p>
                        )}
                        <ul className="grid gap-2 md:grid-cols-2">
                            {batches?.data.map((batch) => (
                                <li key={batch.stock_id}>
                                    <Button
                                        asChild
                                        className="h-auto min-h-11 w-full justify-start whitespace-normal"
                                        variant={
                                            selected?.stock_id ===
                                            batch.stock_id
                                                ? 'default'
                                                : 'outline'
                                        }
                                    >
                                        <Link
                                            preserveScroll
                                            href={index({
                                                query: {
                                                    assignment:
                                                        assignment.assign_id,
                                                    stock: batch.stock_id,
                                                },
                                            })}
                                        >
                                            {batch.worker_name} ·{' '}
                                            {batch.week_start_date}
                                        </Link>
                                    </Button>
                                </li>
                            ))}
                        </ul>
                        {batches && (
                            <Pager page={batches} label="Stock batch pages" />
                        )}
                        {selected && items && (
                            <div className="space-y-2 py-2">
                                <h3 className="font-semibold">
                                    {selected.worker_name} ·{' '}
                                    {selected.week_start_date}
                                </h3>
                                {history && (
                                    <Link
                                        className="text-sm text-brand-blue underline"
                                        href={history.url({
                                            query: { stock: selected.stock_id },
                                        })}
                                    >
                                        View Stock history
                                    </Link>
                                )}
                                {window && (
                                    <p className="text-sm text-muted-foreground">
                                        {windowLabels[window]}
                                    </p>
                                )}
                                {enabled &&
                                    mode === 'supervisor' &&
                                    active &&
                                    selectedStop &&
                                    ['pending', 'arrived'].includes(
                                        selectedStop.status,
                                    ) && (
                                        <CollectionException
                                            key={
                                                assignment.assign_id +
                                                selected.stock_id
                                            }
                                            assignment={assignment.assign_id}
                                            stock={selected.stock_id}
                                        />
                                    )}
                                {enabled && kinds.length > 0 && (
                                    <div
                                        aria-label="Handover operations"
                                        className="flex flex-wrap gap-2"
                                    >
                                        {kinds.map((entry) => (
                                            <Button
                                                key={entry}
                                                size="sm"
                                                variant={
                                                    kind === entry
                                                        ? 'default'
                                                        : 'outline'
                                                }
                                                aria-pressed={kind === entry}
                                                onClick={() =>
                                                    setSelectedKind(entry)
                                                }
                                            >
                                                {transferLabels[entry]}
                                            </Button>
                                        ))}
                                    </div>
                                )}
                                {enabled && kind === 'receipt' && next && (
                                    <p className="text-sm text-muted-foreground">
                                        Complete or skip all journey stops
                                        before receiving stock.
                                    </p>
                                )}
                                <Transfer
                                    key={
                                        assignment.assign_id +
                                        ':' +
                                        selected.stock_id +
                                        ':' +
                                        kind +
                                        ':' +
                                        (items.data[0]?.item_id ?? '')
                                    }
                                    kind={kind}
                                    assignment={assignment.assign_id}
                                    stock={selected.stock_id}
                                    items={items.data.map((item) => ({
                                        ...item,
                                        eligible: Boolean(
                                            enabled &&
                                            kind &&
                                            item.operations[kind],
                                        ),
                                    }))}
                                    visitId={selectedStop?.visit_id ?? null}
                                    itemHistory={
                                        history
                                            ? (item) =>
                                                  detail.url(item) +
                                                  '#custody-history'
                                            : undefined
                                    }
                                />
                                <Pager page={items} label="Net pages" />
                            </div>
                        )}
                    </section>
                    <section
                        className="space-y-2"
                        aria-labelledby="recent-handovers"
                    >
                        <h2
                            id="recent-handovers"
                            className="font-semibold text-brand-blue"
                        >
                            Recent handovers
                        </h2>
                        {recent.length === 0 && (
                            <p className="text-sm text-muted-foreground">
                                No handover attempts recorded.
                            </p>
                        )}
                        <ul className="space-y-2">
                            {recent.map((entry) => (
                                <li
                                    key={entry.handover_id}
                                    className="rounded-lg border bg-white p-3 text-sm"
                                >
                                    {handoverLabels[entry.type]} ·{' '}
                                    <span className="capitalize">
                                        {entry.status}
                                    </span>{' '}
                                    · {formatTime(entry.handover_date)}
                                </li>
                            ))}
                        </ul>
                    </section>
                    {operation && (
                        <VisitDialog
                            assignment={assignment.assign_id}
                            stock={selected?.stock_id}
                            {...operation}
                            onClose={() => setOperation(null)}
                        />
                    )}
                </>
            )}
        </main>
    );
}
