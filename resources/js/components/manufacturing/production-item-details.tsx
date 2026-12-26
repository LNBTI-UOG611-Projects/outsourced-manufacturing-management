import { Head, Link, useForm } from '@inertiajs/react';
import { ArrowLeft, ClipboardCheck, Flag } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import {
    custodyLabels,
    manufacturingLabels,
    type ProductionItem,
} from '@/components/manufacturing/production-dashboard';
import {
    directions,
    HistoryPages,
    type HistoryPage,
} from '@/components/manufacturing/stock-history';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { dashboard as managerDashboard } from '@/routes/manager';
import { index as managerHistory } from '@/routes/manager/stock-history';
import { dashboard as supervisorDashboard } from '@/routes/supervisor';
import { report, resolve, verify } from '@/routes/supervisor/production-items';
import { index as supervisorHistory } from '@/routes/supervisor/stock-history';
import { items as weeklyItems } from '@/routes/supervisor/weekly-stock';

const categories = {
    missing_item: 'Missing item',
    manufacturing_defect: 'Manufacturing defect',
    incorrect_item: 'Incorrect item',
    handover_inconsistency: 'Handover inconsistency',
    other: 'Other',
};

type Discrepancy = {
    discrepancy_id: string;
    category: keyof typeof categories;
    description: string;
    status: 'open' | 'resolved';
    reported_at: string;
    reporter_name: string;
    resolved_at: string | null;
    resolution_note: string | null;
    resolver_name: string | null;
    resolution_outcome?: string | null;
    report_source?: string;
    originating_handover_id?: string | null;
    recorded_at?: string;
};

type TransferEvidence = {
    id: string;
    at: string;
    direction: keyof typeof directions;
    outcome: 'transferred' | 'not_transferred';
    handover_status: string;
    sender: string | null;
    recipient: string | null;
    actor: string | null;
    route: string | null;
    driver: string | null;
    assignment: string | null;
    visit: string | null;
    snapshot: {
        status: keyof typeof manufacturingLabels;
        progress: number;
        completed_at: string | null;
        classification: string;
    } | null;
    reason: string | null;
    evidence: 'recorded' | 'legacy' | 'needs_review';
    current_cycle: boolean;
};

const classificationLabels: Record<string, string> = {
    initial_dispatch: 'Initial dispatch',
    unused_redispatch: 'Unused-stock redispatch',
    incomplete_continuation: 'Continuation dispatch',
    worker_delivery: 'Worker delivery',
    completed_manufacturing: 'Completed manufacturing',
    incomplete_manufacturing: 'Incomplete manufacturing',
    unused_stock: 'Returned unused stock',
    undelivered_continuation: 'Returned undelivered continuation',
};

export type ProductionItemDetailsProps = {
    item: ProductionItem & {
        completed_at: string | null;
        verified_at: string | null;
        applied_unit_price: string;
        week_start_date: string;
    };
    custody: {
        state: keyof typeof custodyLabels;
        deliveredAt: string | null;
        dispatchedAt: string | null;
        deliveryVisitStatus: string | null;
        collectedAt: string | null;
        returnedAt: string | null;
        hasUnscopedTransfer: boolean;
    };
    verifier: string | null;
    blockReason: string | null;
    canMutate: boolean;
    historyQuery: string | null;
    transfers: HistoryPage<TransferEvidence>;
    discrepancies: {
        data: Discrepancy[];
        total: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
};

const timestampFormat = new Intl.DateTimeFormat('en-GB', {
    dateStyle: 'medium',
    timeStyle: 'short',
    timeZone: 'Asia/Colombo',
});
const time = (value: string | null) =>
    value
        ? timestampFormat.format(
              new Date(value.replace(' ', 'T').replace(/([+-]\d\d)$/, '$1:00')),
          )
        : '—';
const textareaStyle =
    'min-h-24 w-full rounded-md border border-ash-300 bg-white p-2 aria-invalid:border-brand-red';
const dialogStyle =
    'application-shell max-h-[90dvh] overflow-y-auto rounded-2xl bg-white text-soft-black';
const errorStyle =
    'space-y-1 rounded-lg border border-brand-red/40 bg-brand-red-light p-3 text-sm text-brand-red';

function Errors({ errors }: { errors: Record<string, string> }) {
    const messages = Object.values(errors);
    return (
        messages.length > 0 && (
            <div className={errorStyle} role="alert">
                {messages.map((message) => (
                    <p key={message}>{message}</p>
                ))}
            </div>
        )
    );
}

function VerifyDialog({
    item,
    historyQuery,
}: {
    item: ProductionItem;
    historyQuery: string | null;
}) {
    const [open, setOpen] = useState(false);
    const form = useForm({ confirmed: true });
    return (
        <Dialog
            open={open}
            onOpenChange={(value) => {
                if (!form.processing) {
                    setOpen(value);
                    form.clearErrors();
                }
            }}
        >
            <DialogTrigger asChild>
                <Button>
                    <ClipboardCheck aria-hidden="true" /> Verify net
                </Button>
            </DialogTrigger>
            <DialogContent
                className={dialogStyle}
                overlayClassName="bg-brand-blue/45 backdrop-blur-sm"
            >
                <DialogHeader>
                    <DialogTitle className="text-brand-blue">
                        Confirm verification
                    </DialogTitle>
                    <DialogDescription>
                        Confirm that you physically inspected{' '}
                        {item.unique_net_no} after its return to the company.
                    </DialogDescription>
                </DialogHeader>
                <Errors errors={form.errors} />
                <DialogFooter>
                    <Button
                        variant="outline"
                        disabled={form.processing}
                        onClick={() => setOpen(false)}
                    >
                        Cancel
                    </Button>
                    <Button
                        disabled={form.processing}
                        onClick={() =>
                            form.post(
                                verify.url(item.item_id, {
                                    query: { history_query: historyQuery },
                                }),
                                {
                                    preserveScroll: true,
                                    onSuccess: () => setOpen(false),
                                },
                            )
                        }
                    >
                        Confirm verification
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

function DiscrepancyDialog({
    itemId,
    issue,
    historyQuery,
}: {
    itemId: string;
    issue?: Discrepancy;
    historyQuery: string | null;
}) {
    const [open, setOpen] = useState(false);
    const reportForm = useForm({
        submission_id: '',
        category: '',
        description: '',
    });
    const resolveForm = useForm({ resolution_note: '' });
    const processing = reportForm.processing || resolveForm.processing;
    const title = issue ? 'Resolve discrepancy' : 'Report discrepancy';

    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        const options = {
            preserveScroll: true,
            onSuccess: () => setOpen(false),
        };
        if (issue)
            resolveForm.patch(
                resolve.url(
                    { itemId, discrepancyId: issue.discrepancy_id },
                    { query: { history_query: historyQuery } },
                ),
                options,
            );
        else
            reportForm.post(
                report.url(itemId, { query: { history_query: historyQuery } }),
                options,
            );
    }

    return (
        <Dialog
            open={open}
            onOpenChange={(value) => {
                if (processing) return;
                setOpen(value);
                reportForm.clearErrors();
                resolveForm.clearErrors();
                if (value && !issue)
                    reportForm.setData({
                        submission_id: crypto.randomUUID(),
                        category: '',
                        description: '',
                    });
                if (value && issue) resolveForm.reset();
            }}
        >
            <DialogTrigger asChild>
                <Button type="button" variant="outline">
                    <Flag aria-hidden="true" /> {title}
                </Button>
            </DialogTrigger>
            <DialogContent
                className={dialogStyle}
                overlayClassName="bg-brand-blue/45 backdrop-blur-sm"
            >
                <DialogHeader>
                    <DialogTitle className="text-brand-blue">
                        {title}
                    </DialogTitle>
                    <DialogDescription>
                        {issue
                            ? 'Record the evidence that supports closing this discrepancy.'
                            : 'Describe the physical item or handover issue you observed.'}
                    </DialogDescription>
                </DialogHeader>
                <form onSubmit={submit} className="space-y-4">
                    <Errors
                        errors={issue ? resolveForm.errors : reportForm.errors}
                    />
                    {issue ? (
                        <div className="space-y-1">
                            <Label htmlFor="resolution-note">
                                Resolution note
                            </Label>
                            <textarea
                                id="resolution-note"
                                className={textareaStyle}
                                required
                                maxLength={2000}
                                value={resolveForm.data.resolution_note}
                                aria-invalid={Boolean(
                                    resolveForm.errors.resolution_note,
                                )}
                                onChange={(event) =>
                                    resolveForm.setData(
                                        'resolution_note',
                                        event.target.value,
                                    )
                                }
                            />
                        </div>
                    ) : (
                        <>
                            <div className="space-y-1">
                                <Label htmlFor="discrepancy-category">
                                    Category
                                </Label>
                                <select
                                    id="discrepancy-category"
                                    className="h-10 w-full rounded-md border border-ash-300 bg-white px-2"
                                    required
                                    value={reportForm.data.category}
                                    onChange={(event) =>
                                        reportForm.setData(
                                            'category',
                                            event.target.value,
                                        )
                                    }
                                >
                                    <option value="">Select a category</option>
                                    {Object.entries(categories)
                                        .filter(([value]) =>
                                            [
                                                'missing_item',
                                                'manufacturing_defect',
                                            ].includes(value),
                                        )
                                        .map(([value, label]) => (
                                            <option key={value} value={value}>
                                                {label}
                                            </option>
                                        ))}
                                </select>
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="discrepancy-description">
                                    Description
                                </Label>
                                <textarea
                                    id="discrepancy-description"
                                    className={textareaStyle}
                                    required
                                    maxLength={2000}
                                    value={reportForm.data.description}
                                    aria-invalid={Boolean(
                                        reportForm.errors.description,
                                    )}
                                    onChange={(event) =>
                                        reportForm.setData(
                                            'description',
                                            event.target.value,
                                        )
                                    }
                                />
                            </div>
                        </>
                    )}
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            disabled={processing}
                            onClick={() => setOpen(false)}
                        >
                            Cancel
                        </Button>
                        <Button type="submit" disabled={processing}>
                            {title}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function TransferTimeline({
    transfers,
    review,
}: {
    transfers: HistoryPage<TransferEvidence>;
    review: boolean;
}) {
    return (
        <section
            id="custody-history"
            aria-labelledby="custody-history-heading"
            className="scroll-mt-24 space-y-3"
        >
            <h2
                id="custody-history-heading"
                className="font-semibold text-brand-blue"
            >
                Custody history
            </h2>
            <p className="text-sm text-muted-foreground">
                Handover times use Asia/Colombo. An unsuccessful attempt is
                evidence for investigation and does not establish fault.
            </p>
            {review && (
                <p className={errorStyle}>
                    The custody chain contains evidence that needs review.
                </p>
            )}
            {transfers.total === 0 && (
                <p className="rounded-lg border bg-white p-4 text-sm">
                    No item-level transfer attempts recorded.
                </p>
            )}
            <ol className="space-y-3">
                {transfers.data.map((event) => (
                    <li
                        key={event.id}
                        className="space-y-2 rounded-lg border bg-white p-4"
                    >
                        <div className="flex flex-wrap justify-between gap-2">
                            <div>
                                <h3 className="font-semibold text-brand-blue">
                                    {directions[event.direction]}
                                </h3>
                                {event.snapshot && (
                                    <p className="text-sm">
                                        {
                                            classificationLabels[
                                                event.snapshot.classification
                                            ]
                                        }
                                    </p>
                                )}
                            </div>
                            <time className="text-sm text-muted-foreground">
                                {time(event.at)}
                            </time>
                        </div>
                        <p className="text-sm">
                            <strong
                                className={
                                    event.outcome === 'not_transferred'
                                        ? 'text-brand-red'
                                        : 'text-brand-blue'
                                }
                            >
                                {event.outcome === 'transferred'
                                    ? 'Transferred'
                                    : 'Not transferred'}
                            </strong>
                            {' · Overall handover: '}
                            <span className="capitalize">
                                {event.handover_status}
                            </span>
                            {review
                                ? ''
                                : event.current_cycle
                                  ? ' · Current custody cycle'
                                  : ' · Earlier custody cycle'}
                        </p>
                        {event.sender && (
                            <p className="text-sm">
                                {event.sender} → {event.recipient}
                            </p>
                        )}
                        {event.route && (
                            <p className="text-sm">
                                {event.route} · Driver: {event.driver}
                            </p>
                        )}
                        <p className="text-sm">
                            Recorded by {event.actor ?? '—'}
                        </p>
                        {event.snapshot && (
                            <p className="text-sm">
                                At handover:{' '}
                                {manufacturingLabels[event.snapshot.status]} ·{' '}
                                {event.snapshot.progress}%
                                {event.snapshot.completed_at &&
                                    ' · Completed ' +
                                        time(event.snapshot.completed_at)}
                            </p>
                        )}
                        {event.evidence === 'legacy' && (
                            <p className="text-sm text-muted-foreground">
                                Legacy evidence · Historical manufacturing
                                snapshot unavailable
                            </p>
                        )}
                        {event.evidence === 'needs_review' && (
                            <p className={errorStyle}>
                                Recorded evidence needs review.
                            </p>
                        )}
                        {event.reason && (
                            <p className="text-sm break-words whitespace-pre-wrap">
                                Reason: {event.reason}
                            </p>
                        )}
                        <details className="text-sm text-muted-foreground">
                            <summary className="cursor-pointer">
                                References
                            </summary>
                            <p className="break-all">Handover: {event.id}</p>
                            {event.assignment && (
                                <p className="break-all">
                                    Assignment: {event.assignment}
                                </p>
                            )}
                            {event.visit && (
                                <p className="break-all">
                                    Visit: {event.visit}
                                </p>
                            )}
                        </details>
                    </li>
                ))}
            </ol>
            <HistoryPages page={transfers} label="Custody history pages" />
        </section>
    );
}

export default function ProductionItemDetails({
    manager,
    item,
    custody,
    verifier,
    blockReason,
    canMutate,
    discrepancies,
    transfers,
    historyQuery,
}: ProductionItemDetailsProps & { manager: boolean }) {
    const dashboard = manager ? managerDashboard : supervisorDashboard;
    const history = manager ? managerHistory : supervisorHistory;
    const facts = [
        [
            'Manufacturing status',
            manufacturingLabels[item.status] +
                ' · ' +
                item.progress_percent +
                '%',
        ],
        ['Manufacturing completion', time(item.completed_at)],
        [
            'Custody',
            custody.state === 'awaiting_delivery' && custody.dispatchedAt
                ? 'Dispatched · With driver'
                : custodyLabels[custody.state],
        ],
        ['Company dispatch', time(custody.dispatchedAt)],
        ['Delivery to worker', time(custody.deliveredAt)],
        ['Delivery visit', custody.deliveryVisitStatus ?? '—'],
        ['Collection from worker', time(custody.collectedAt)],
        ['Company receipt', time(custody.returnedAt)],
        ['Verified at', time(item.verified_at)],
        ['Verified by', verifier ?? '—'],
    ];
    return (
        <div className="mx-auto max-w-5xl space-y-5">
            <Head title={item.unique_net_no + ' · Production'} />
            <nav
                aria-label="Production navigation"
                className="flex flex-wrap gap-2"
            >
                <Button asChild variant="outline">
                    <Link
                        href={dashboard({
                            query: { week: item.week_start_date },
                        })}
                    >
                        <ArrowLeft aria-hidden="true" /> Production dashboard
                    </Link>
                </Button>
                <Button asChild variant="outline">
                    <Link
                        href={
                            history.url() +
                            (historyQuery ? '?' + historyQuery : '')
                        }
                    >
                        Stock history
                    </Link>
                </Button>
                <Button asChild variant="outline">
                    <a href="#custody-history">Custody evidence</a>
                </Button>
                {!manager && (
                    <Button asChild variant="outline">
                        <Link href={weeklyItems(item.stock_id)}>
                            Weekly StockItems
                        </Link>
                    </Button>
                )}
            </nav>
            <header>
                <h1 className="text-2xl font-bold text-brand-blue">
                    {item.unique_net_no}
                </h1>
                <p className="text-muted-foreground">
                    {item.type_name} · {item.worker_name} · {item.zone_name}
                </p>
            </header>
            <dl className="grid gap-2 rounded-lg border bg-white p-4 sm:grid-cols-2 lg:grid-cols-3">
                {facts.map(([label, value]) => (
                    <div key={label} className="p-1">
                        <dt className="text-sm text-muted-foreground">
                            {label}
                        </dt>
                        <dd className="font-medium">{value}</dd>
                    </div>
                ))}
            </dl>
            <section
                aria-labelledby="verification-heading"
                className="space-y-2 rounded-lg border bg-white p-4"
            >
                <h2
                    id="verification-heading"
                    className="font-semibold text-brand-blue"
                >
                    Manufacturing verification
                </h2>
                {item.status === 'verified' ? (
                    <p className="text-sm">Verified.</p>
                ) : blockReason ? (
                    <p className={errorStyle}>{blockReason}</p>
                ) : (
                    <p className="text-sm">
                        Valid collection and company receipt recorded. The net
                        is eligible for inspection and verification.
                    </p>
                )}
                {!canMutate && (
                    <p className="text-sm text-muted-foreground">
                        {manager
                            ? 'Manager access is read-only.'
                            : 'Verification and discrepancy changes are unavailable in this environment.'}
                    </p>
                )}
                {canMutate && !blockReason && (
                    <VerifyDialog item={item} historyQuery={historyQuery} />
                )}
            </section>
            <section
                aria-labelledby="discrepancy-heading"
                className="space-y-3"
            >
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <h2
                        id="discrepancy-heading"
                        className="font-semibold text-brand-blue"
                    >
                        Discrepancies
                    </h2>
                    {canMutate && item.status !== 'verified' && (
                        <DiscrepancyDialog
                            itemId={item.item_id}
                            historyQuery={historyQuery}
                        />
                    )}
                </div>
                {discrepancies.total === 0 && (
                    <p className="rounded-lg border bg-white p-4 text-sm">
                        No discrepancies recorded.
                    </p>
                )}
                <ul className="space-y-2">
                    {discrepancies.data.map((issue) => (
                        <li
                            key={issue.discrepancy_id}
                            className="space-y-2 rounded-lg border bg-white p-4"
                        >
                            <p className="font-semibold">
                                {categories[issue.category]} ·{' '}
                                <span
                                    className={
                                        issue.status === 'open'
                                            ? 'text-brand-red'
                                            : 'text-brand-blue'
                                    }
                                >
                                    {issue.status === 'open'
                                        ? 'Open'
                                        : 'Resolved'}
                                </span>
                            </p>
                            <p className="text-sm break-words whitespace-pre-wrap">
                                {issue.description}
                            </p>
                            <p className="text-xs text-muted-foreground">
                                Reported by {issue.reporter_name} ·{' '}
                                {time(issue.reported_at)}
                            </p>
                            {issue.report_source ===
                                'legacy_reconciliation' && (
                                <p className="text-xs text-muted-foreground">
                                    Reconciled from the original receiver
                                    confirmation; recorded:{' '}
                                    {time(issue.recorded_at ?? null)}.
                                </p>
                            )}
                            {issue.status === 'resolved' && (
                                <>
                                    <p className="text-sm break-words whitespace-pre-wrap">
                                        {issue.resolution_outcome && (
                                            <span className="block text-xs font-medium">
                                                Decision:{' '}
                                                {issue.resolution_outcome.replaceAll(
                                                    '_',
                                                    ' ',
                                                )}
                                            </span>
                                        )}
                                        {issue.resolution_note}
                                    </p>
                                    <p className="text-xs text-muted-foreground">
                                        Resolved by {issue.resolver_name} ·{' '}
                                        {time(issue.resolved_at)}
                                    </p>
                                </>
                            )}
                            {canMutate &&
                                item.status !== 'verified' &&
                                issue.status === 'open' && (
                                    <DiscrepancyDialog
                                        itemId={item.item_id}
                                        issue={issue}
                                        historyQuery={historyQuery}
                                    />
                                )}
                        </li>
                    ))}
                </ul>
                <nav className="flex gap-2" aria-label="Discrepancy pages">
                    {discrepancies.prev_page_url && (
                        <Button asChild variant="outline" size="sm">
                            <Link
                                preserveScroll
                                href={discrepancies.prev_page_url}
                            >
                                Previous page
                            </Link>
                        </Button>
                    )}
                    {discrepancies.next_page_url && (
                        <Button asChild variant="outline" size="sm">
                            <Link
                                preserveScroll
                                href={discrepancies.next_page_url}
                            >
                                Next page
                            </Link>
                        </Button>
                    )}
                </nav>
            </section>
            <TransferTimeline
                transfers={transfers}
                review={
                    custody.state === 'needs_review' ||
                    custody.hasUnscopedTransfer
                }
            />
        </div>
    );
}
