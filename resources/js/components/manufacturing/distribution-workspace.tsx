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
    deliver,
    index as driverIndex,
    visit,
} from '@/routes/driver/stock-route';
import { index as managerIndex } from '@/routes/manager/stock-dispatch';
import {
    index as supervisorIndex,
    store,
} from '@/routes/supervisor/stock-dispatch';

type VisitAction = 'arrive' | 'depart' | 'skip';
type Outcome = 'transferred' | 'not_transferred';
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
type Net = {
    item_id: string;
    net: string;
    type: string;
    custody: string;
    eligible: boolean;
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
        { count: number; week: string; examples: string[] }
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
    network,
}: {
    errors: Record<string, string>;
    network: boolean;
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

function VisitDialog({
    assignment,
    stock,
    stop,
    action,
    onClose,
}: {
    assignment: string;
    stock?: string;
    stop: Stop;
    action: VisitAction;
    onClose: () => void;
}) {
    const form = useForm({ confirmed: true, reason: '' });
    const [network, setNetwork] = useState(false);
    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        form.post(
            visit.url(
                { assignmentId: assignment, stopId: stop.stop_id, action },
                { query: { stock } },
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
                            variant="outline"
                            onClick={onClose}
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

function Transfer({
    dispatch,
    assignment,
    stock,
    items,
    visitId,
}: {
    dispatch: boolean;
    assignment: string;
    stock: string;
    items: Net[];
    visitId: string | null;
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
    const label = dispatch ? 'dispatch' : 'delivery';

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
        if (!dispatch && !visitId) return;
        const href = dispatch
            ? store.url(assignment)
            : deliver.url({ assignmentId: assignment, visitId: visitId ?? '' });
        form.post(href, {
            preserveScroll: true,
            onSuccess: () => {
                setOutcomes({});
                setOpen(false);
                setNetwork(false);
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
                                {item.net}
                            </p>
                            <p className="text-sm text-muted-foreground">
                                {item.type} · {item.custody}
                            </p>
                        </div>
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
                                        Transferred
                                    </option>
                                    <option value="not_transferred">
                                        Not transferred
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
                            {successful} transferred · {attempted - successful}{' '}
                            not transferred.{' '}
                            {dispatch
                                ? 'Confirm the Driver physically received each transferred net.'
                                : 'Confirm the Worker physically received each transferred net.'}
                        </DialogDescription>
                    </DialogHeader>
                    <form className="space-y-3" onSubmit={submit}>
                        <Alerts errors={form.errors} network={network} />
                        {successful !== attempted && (
                            <div className="space-y-1">
                                <Label htmlFor="handover-reason">
                                    Reason for items not transferred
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
                                variant="outline"
                                onClick={() => setOpen(false)}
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
    const views = {
        manager: { index: managerIndex, title: 'Stock distribution' },
        supervisor: { index: supervisorIndex, title: 'Stock dispatch' },
        driver: { index: driverIndex, title: 'Route and handovers' },
    };
    const { index, title } = views[mode];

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
                                {entry.route_name} · {entry.schedule_date}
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
                        {!active && (
                            <p className={alertStyle}>
                                This assignment is historical or does not have a
                                valid active journey.
                            </p>
                        )}
                        <p className="font-semibold">
                            Outstanding driver-held nets · {outstanding}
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
                                <Transfer
                                    key={
                                        assignment.assign_id +
                                        ':' +
                                        selected.stock_id +
                                        ':' +
                                        (items.data[0]?.item_id ?? '')
                                    }
                                    dispatch={mode === 'supervisor'}
                                    assignment={assignment.assign_id}
                                    stock={selected.stock_id}
                                    items={items.data.map((item) =>
                                        enabled && mode !== 'manager'
                                            ? item
                                            : { ...item, eligible: false },
                                    )}
                                    visitId={selectedStop?.visit_id ?? null}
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
                                    {entry.type === 'company_to_driver'
                                        ? 'Company dispatch'
                                        : 'Worker delivery'}{' '}
                                    ·{' '}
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
