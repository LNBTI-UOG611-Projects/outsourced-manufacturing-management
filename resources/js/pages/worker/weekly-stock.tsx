import { Head, Link, router, useForm } from '@inertiajs/react';
import { ChevronLeft, ChevronRight, Package, Search } from 'lucide-react';
import { useRef, useState, type FormEvent } from 'react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { index, progress } from '@/routes/worker/weekly-stock';

const statuses = {
    planned: 'Manufacturing not started',
    in_progress: 'Manufacturing in progress',
    completed: 'Manufacturing Completed',
    verified: 'Verified',
    partially_completed: 'Partially completed',
    not_manufactured: 'Not manufactured',
    cancelled: 'Cancelled',
};

type Item = {
    item_id: string;
    unique_net_no: string;
    type_name: string;
    status: keyof typeof statuses;
    progress_percent: number;
    custody:
        | 'awaiting_delivery'
        | 'with_worker'
        | 'transferred_away'
        | 'needs_review';
    can_update: boolean;
};

type Filters = {
    week?: string;
    search?: string;
    status?: keyof typeof statuses;
    page?: number;
};
type Props = {
    week: string;
    weekEnd: string;
    currentWeek: string;
    previousWeek: string | null;
    nextWeek: string | null;
    assigned: number;
    completed: number;
    progressEnabled: boolean;
    filters: Filters;
    items: {
        data: Item[];
        current_page: number;
        last_page: number;
        next_page_url: string | null;
        prev_page_url: string | null;
    } | null;
};

const custodyLabels = {
    awaiting_delivery: 'Awaiting delivery',
    with_worker: 'Delivered',
    transferred_away: 'Transferred from your custody',
    needs_review: 'Delivery needs review',
};

const dateFormat = new Intl.DateTimeFormat('en-GB', {
    dateStyle: 'medium',
    timeZone: 'UTC',
});
const formatDate = (date: string) =>
    dateFormat.format(new Date(date + 'T00:00:00Z'));
const selectClass =
    'min-h-11 rounded-lg border bg-white px-2 text-sm focus-visible:ring-2 focus-visible:ring-ring';

function ProgressEditor({
    item,
    query,
    onClose,
}: {
    item: Item;
    query: Filters;
    onClose: () => void;
}) {
    const form = useForm({
        sections: Math.floor(item.progress_percent / 20),
        expected_progress_percent: item.progress_percent,
    });
    const [confirming, setConfirming] = useState(false);
    const [networkError, setNetworkError] = useState('');
    const sending = useRef(false);
    const errors = Object.values(form.errors);

    function save(sections: number) {
        if (sending.current) return;
        sending.current = true;
        setNetworkError('');
        form.clearErrors();
        form.transform((data) => ({ ...data, sections }));
        form.patch(progress.url(item.item_id, { query }), {
            preserveScroll: true,
            onSuccess: onClose,
            onError: () => setConfirming(false),
            onNetworkError: () => {
                setNetworkError(
                    'Connection lost. Refresh before retrying to check what was saved.',
                );
                return false;
            },
            onHttpException: () => {
                setNetworkError(
                    'The update could not be confirmed. Refresh to check access and saved progress.',
                );
                return false;
            },
            onFinish: () => {
                sending.current = false;
            },
        });
    }

    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open && !sending.current) onClose();
            }}
        >
            <DialogContent
                className="application-shell max-h-[90dvh] overflow-y-auto rounded-2xl border-0 bg-white p-5 text-soft-black shadow-2xl sm:max-w-lg sm:p-6"
                overlayClassName="bg-brand-blue/45 backdrop-blur-sm"
            >
                <DialogHeader className="pr-7 text-left">
                    <DialogTitle className="text-xl text-brand-blue">
                        {confirming
                            ? 'Confirm completion'
                            : 'Update manufacturing progress'}
                    </DialogTitle>
                    <DialogDescription>
                        {item.unique_net_no} · {item.type_name}
                    </DialogDescription>
                </DialogHeader>
                <p className="font-medium">
                    Saved progress · {item.progress_percent}%
                    {item.progress_percent % 20 === 0
                        ? ` · ${item.progress_percent / 20} of 5 sections`
                        : ' · Previously reported percentage'}
                </p>
                {(errors.length > 0 || networkError) && (
                    <div
                        role="alert"
                        className="space-y-2 rounded-lg border border-brand-red/40 bg-brand-red-light p-3 text-sm text-brand-red"
                    >
                        {errors.map((message) => (
                            <p key={message}>{message}</p>
                        ))}
                        {networkError && <p>{networkError}</p>}
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            onClick={() =>
                                router.reload({ onSuccess: onClose })
                            }
                        >
                            Refresh saved progress
                        </Button>
                    </div>
                )}
                {confirming ? (
                    <>
                        <p className="text-sm text-muted-foreground">
                            Confirm that all five sections are finished. Your
                            Supervisor can verify the completed net later.
                        </p>
                        <DialogFooter>
                            <Button
                                variant="outline"
                                disabled={form.processing}
                                onClick={() => setConfirming(false)}
                            >
                                Keep editing
                            </Button>
                            <Button
                                disabled={form.processing || !!networkError}
                                onClick={() => save(5)}
                            >
                                {form.processing
                                    ? 'Saving…'
                                    : 'Confirm completion'}
                            </Button>
                        </DialogFooter>
                    </>
                ) : (
                    <>
                        <fieldset>
                            <legend className="mb-2 text-sm font-semibold">
                                Completed sections
                            </legend>
                            <div className="grid grid-cols-5 gap-2">
                                {[1, 2, 3, 4, 5].map((sections) => (
                                    <label
                                        key={sections}
                                        className="relative cursor-pointer"
                                    >
                                        <input
                                            type="radio"
                                            name="completed-sections"
                                            value={sections}
                                            checked={
                                                form.data.sections === sections
                                            }
                                            disabled={
                                                sections * 20 <=
                                                    item.progress_percent ||
                                                form.processing
                                            }
                                            onChange={() =>
                                                form.setData(
                                                    'sections',
                                                    sections,
                                                )
                                            }
                                            className="peer sr-only"
                                        />
                                        <span className="flex min-h-11 items-center justify-center rounded-lg border font-semibold peer-checked:border-brand-blue peer-checked:bg-brand-blue peer-checked:text-white peer-focus-visible:ring-2 peer-focus-visible:ring-ring peer-disabled:opacity-45">
                                            {sections}
                                            <span className="sr-only">
                                                {' '}
                                                of 5 sections
                                            </span>
                                        </span>
                                    </label>
                                ))}
                            </div>
                        </fieldset>
                        <DialogFooter className="gap-2 sm:flex-wrap">
                            <Button
                                variant="outline"
                                disabled={
                                    form.processing ||
                                    !!networkError ||
                                    form.data.sections * 20 <=
                                        item.progress_percent
                                }
                                onClick={() => {
                                    if (form.data.sections === 5)
                                        setConfirming(true);
                                    else save(form.data.sections);
                                }}
                            >
                                {form.processing ? 'Saving…' : 'Save progress'}
                            </Button>
                            <Button
                                disabled={form.processing || !!networkError}
                                onClick={() => setConfirming(true)}
                            >
                                Mark full net as completed
                            </Button>
                        </DialogFooter>
                    </>
                )}
            </DialogContent>
        </Dialog>
    );
}

function StockFilters({ filters, week }: { filters: Filters; week: string }) {
    const form = useForm({
        search: filters.search ?? '',
        status: filters.status ?? '',
    });
    const hasAppliedFilters = Boolean(filters.search || filters.status);
    const canClear = hasAppliedFilters || form.data.search || form.data.status;

    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        form.transform((values) => ({ ...values, week }));
        form.get(index.url(), { preserveScroll: true });
    }

    function clear() {
        form.setData({ search: '', status: '' });
        if (hasAppliedFilters) {
            form.transform(() => ({ week }));
            form.get(index.url(), { preserveScroll: true });
        }
    }

    return (
        <form
            onSubmit={submit}
            className="grid gap-3 rounded-xl border bg-card p-3 sm:grid-cols-[minmax(0,1fr)_11rem] sm:items-end md:grid-cols-[minmax(0,1fr)_11rem_auto]"
        >
            <div className="grid min-w-0 gap-1.5">
                <Label htmlFor="worker-net-search">Net number</Label>
                <Input
                    className="min-h-11"
                    id="worker-net-search"
                    placeholder="Search net number"
                    maxLength={120}
                    value={form.data.search}
                    onChange={(event) =>
                        form.setData('search', event.target.value)
                    }
                />
            </div>
            <div className="grid gap-1.5">
                <Label htmlFor="worker-net-status">Manufacturing status</Label>
                <select
                    className={selectClass}
                    id="worker-net-status"
                    value={form.data.status}
                    onChange={(event) =>
                        form.setData(
                            'status',
                            event.target.value as typeof form.data.status,
                        )
                    }
                >
                    <option value="">All statuses</option>
                    <option value="planned">Not started</option>
                    <option value="in_progress">In progress</option>
                    <option value="completed">Completed</option>
                    <option value="verified">Verified</option>
                </select>
            </div>
            <div className="grid grid-cols-2 gap-2 sm:col-span-2 sm:flex sm:justify-end md:col-span-1">
                <Button
                    type="submit"
                    variant="outline"
                    className="min-h-11"
                    disabled={form.processing}
                >
                    <Search aria-hidden="true" /> Apply filters
                </Button>
                <Button
                    type="button"
                    variant="outline"
                    className="min-h-11"
                    onClick={clear}
                    disabled={!canClear || form.processing}
                >
                    Clear filters
                </Button>
            </div>
        </form>
    );
}

export default function WorkerWeeklyStock({
    week,
    weekEnd,
    currentWeek,
    previousWeek,
    nextWeek,
    assigned,
    completed,
    filters,
    items,
    progressEnabled,
}: Props) {
    const [editing, setEditing] = useState<Item | null>(null);
    const opener = useRef<HTMLButtonElement | null>(null);
    const query = { ...filters, week };

    return (
        <div className="space-y-4">
            <Head title="My Weekly Stock" />
            <div>
                <h1 className="text-2xl font-bold tracking-tight text-brand-blue sm:text-3xl">
                    My Weekly Stock
                </h1>
                <p className="mt-1 text-sm text-muted-foreground">
                    {formatDate(week)} – {formatDate(weekEnd)}
                </p>
            </div>
            <nav
                aria-label="Production weeks"
                className="grid grid-cols-3 gap-2"
            >
                {previousWeek && (
                    <Button asChild variant="outline" className="min-h-11 px-2">
                        <Link href={index({ query: { week: previousWeek } })}>
                            <ChevronLeft aria-hidden="true" /> Previous
                        </Link>
                    </Button>
                )}
                <Button
                    asChild
                    variant={week === currentWeek ? 'default' : 'outline'}
                    className="col-start-2 min-h-11 px-2"
                >
                    <Link href={index()}>Current week</Link>
                </Button>
                {nextWeek && (
                    <Button
                        asChild
                        variant="outline"
                        className="col-start-3 min-h-11 px-2"
                    >
                        <Link href={index({ query: { week: nextWeek } })}>
                            Next <ChevronRight aria-hidden="true" />
                        </Link>
                    </Button>
                )}
            </nav>
            <dl className="grid grid-cols-3 gap-2">
                {(
                    [
                        ['Assigned', assigned],
                        ['Completed', completed],
                        ['Remaining', assigned - completed],
                    ] as const
                ).map(([label, total]) => (
                    <div
                        key={label}
                        className="rounded-xl border bg-card px-3 py-2"
                    >
                        <dt className="text-xs text-muted-foreground">
                            {label}
                        </dt>
                        <dd className="text-xl font-semibold tabular-nums">
                            {total}
                        </dd>
                    </div>
                ))}
            </dl>

            {items === null ? (
                <div className="rounded-xl border bg-card p-5 text-center">
                    <Package
                        aria-hidden="true"
                        className="mx-auto mb-2 size-6 text-muted-foreground"
                    />
                    <p>No nets are assigned for this week.</p>
                </div>
            ) : (
                <>
                    <StockFilters
                        key={JSON.stringify(query)}
                        filters={filters}
                        week={week}
                    />
                    {items.data.length === 0 && (
                        <p className="rounded-xl border bg-card p-4 text-sm">
                            No nets match these filters.
                        </p>
                    )}
                    <ul className="grid gap-3 sm:grid-cols-2">
                        {items.data.map((item) => (
                            <li
                                key={item.item_id}
                                className="min-w-0 space-y-3 rounded-xl border bg-card p-4"
                            >
                                <div className="flex flex-wrap items-start justify-between gap-2">
                                    <div className="min-w-0">
                                        <p className="font-semibold break-words text-brand-blue">
                                            {item.unique_net_no}
                                        </p>
                                        <p className="text-sm break-words text-muted-foreground">
                                            {item.type_name}
                                        </p>
                                    </div>
                                    <Badge variant="outline">
                                        {item.custody === 'awaiting_delivery' &&
                                        (item.status === 'completed' ||
                                            item.status === 'verified')
                                            ? 'Delivery record unavailable'
                                            : custodyLabels[item.custody]}
                                    </Badge>
                                </div>
                                <div>
                                    <p className="flex flex-wrap justify-between gap-1 text-sm">
                                        <span>{statuses[item.status]}</span>
                                        <strong>
                                            {item.progress_percent}%
                                        </strong>
                                    </p>
                                    <progress
                                        className="mt-2 h-2 w-full accent-brand-blue"
                                        max={100}
                                        value={item.progress_percent}
                                        aria-label={`Manufacturing progress for ${item.unique_net_no}`}
                                    />
                                </div>
                                {item.can_update ? (
                                    <Button
                                        className="min-h-11 w-full"
                                        onClick={(event) => {
                                            opener.current =
                                                event.currentTarget;
                                            setEditing(item);
                                        }}
                                    >
                                        Update progress
                                    </Button>
                                ) : (
                                    progressEnabled &&
                                    ['planned', 'in_progress'].includes(
                                        item.status,
                                    ) &&
                                    item.custody === 'with_worker' && (
                                        <p className="text-sm text-muted-foreground">
                                            Contact your Supervisor to review
                                            this assignment.
                                        </p>
                                    )
                                )}
                            </li>
                        ))}
                    </ul>
                    {items.last_page > 1 && (
                        <nav
                            aria-label="Assignment pages"
                            className="flex items-center justify-between gap-2 text-sm"
                        >
                            {items.prev_page_url && (
                                <Button
                                    asChild
                                    variant="outline"
                                    className="min-h-11"
                                >
                                    <Link href={items.prev_page_url}>
                                        Previous page
                                    </Link>
                                </Button>
                            )}
                            <span>
                                Page {items.current_page} of {items.last_page}
                            </span>
                            {items.next_page_url && (
                                <Button
                                    asChild
                                    variant="outline"
                                    className="min-h-11"
                                >
                                    <Link href={items.next_page_url}>
                                        Next page
                                    </Link>
                                </Button>
                            )}
                        </nav>
                    )}
                </>
            )}
            {editing && (
                <ProgressEditor
                    key={editing.item_id}
                    item={editing}
                    query={query}
                    onClose={() => {
                        setEditing(null);
                        requestAnimationFrame(() => {
                            if (opener.current?.isConnected)
                                opener.current.focus();
                        });
                    }}
                />
            )}
        </div>
    );
}
