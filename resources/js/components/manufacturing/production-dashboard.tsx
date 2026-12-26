import { Head, Link, router } from '@inertiajs/react';
import {
    ChevronLeft,
    ChevronRight,
    ClipboardCheck,
    Search,
} from 'lucide-react';
import { type FormEvent } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { dashboard as managerDashboard } from '@/routes/manager';
import { show as managerItem } from '@/routes/manager/production-items';
import { dashboard as supervisorDashboard } from '@/routes/supervisor';
import { show as supervisorItem } from '@/routes/supervisor/production-items';
import {
    index as weeklyStock,
    items as weeklyItems,
} from '@/routes/supervisor/weekly-stock';

export const manufacturingLabels = {
    planned: 'Not started',
    in_progress: 'In progress',
    completed: 'Completed',
    verified: 'Verified',
    partially_completed: 'Partially completed',
    not_manufactured: 'Not manufactured',
    cancelled: 'Cancelled',
};

export const custodyLabels = {
    awaiting_delivery: 'Awaiting delivery',
    with_worker: 'With worker',
    with_driver: 'Collected · With driver',
    returned_to_company: 'Returned to company',
    needs_review: 'Needs review',
};

const summaryCards = [
    ['planned', 'Planned quantity'],
    ['allocated', 'Allocated nets'],
    ['unallocated', 'Unallocated planned quantity'],
    ['manufactured', 'Manufactured'],
    ['verified', 'Verified'],
    ['remaining', 'Remaining manufacturing'],
    ['completionRate', 'Completion rate'],
    ['verificationRate', 'Verification rate'],
    ['averageProgress', 'Average progress'],
] as const;

const issueCards = [
    ['awaitingDelivery', 'Awaiting delivery'],
    ['awaitingCollection', 'Completed · Awaiting collection'],
    ['awaitingReturn', 'Collected · Awaiting company return'],
    ['awaitingVerification', 'Returned · Awaiting verification'],
    ['openDiscrepancies', 'Open discrepancy records'],
    ['affectedItems', 'Items with open discrepancies'],
    ['custodyIssues', 'Custody records needing review'],
    ['inconsistentBatches', 'Batches needing review'],
] as const;

type Metric = (typeof summaryCards)[number][0] | (typeof issueCards)[number][0];
type Metrics = Record<Metric, number | null>;
type Summary = {
    id: string;
    name: string;
    zone?: string;
    stock_id?: string;
    metrics: Metrics;
};
export type ProductionItem = {
    item_id: string;
    stock_id: string;
    unique_net_no: string;
    worker_name: string;
    zone_name: string;
    type_name: string;
    status: keyof typeof manufacturingLabels;
    progress_percent: number;
    custody: keyof typeof custodyLabels;
    open_discrepancies: number;
    resolved_discrepancies: number;
};

export type ProductionDashboardProps = {
    accessState:
        | 'authorized'
        | 'unassigned'
        | 'conflict'
        | 'restricted'
        | 'unavailable';
    zoneName?: string | null;
    week: string;
    weekEnd: string;
    currentWeek: string;
    previousWeek: string;
    nextWeek: string;
    filters: Record<string, string | number>;
    pageSize: number;
    summary?: Metrics;
    results?: ProductionItem[];
    total?: number;
    workers?: Summary[];
    workerTotal?: number;
    zones?: Summary[];
    zoneTotal?: number;
    zoneOptions?: { zone_id: string; zone_name: string }[];
};

const dateFormat = new Intl.DateTimeFormat('en-GB', {
    dateStyle: 'medium',
    timeZone: 'UTC',
});
const date = (value: string) =>
    dateFormat.format(new Date(value + 'T00:00:00Z'));
const selectStyle =
    'h-10 w-full rounded-md border border-ash-300 bg-white px-2 text-sm';

function metricValue(metric: Metric, metrics: Metrics) {
    const value = metrics[metric];
    if (value === null) return '—';
    return ['completionRate', 'verificationRate', 'averageProgress'].includes(
        metric,
    )
        ? value.toLocaleString() + '%'
        : value.toLocaleString();
}

function MetricsGrid({
    cards,
    metrics,
}: {
    cards: readonly (readonly [Metric, string])[];
    metrics: Metrics;
}) {
    return (
        <dl className="grid grid-cols-2 gap-2 lg:grid-cols-3 xl:grid-cols-4">
            {cards.map(([key, label]) => (
                <div key={key} className="rounded-lg border bg-white p-3">
                    <dt className="text-sm text-muted-foreground">{label}</dt>
                    <dd className="mt-1 text-xl font-semibold text-brand-blue">
                        {metricValue(key, metrics)}
                    </dd>
                </div>
            ))}
        </dl>
    );
}

function Pager({
    page,
    total,
    size,
    href,
    label,
}: {
    page: number;
    total: number;
    size: number;
    href: (page: number) => string;
    label: string;
}) {
    if (page === 1 && total <= size) return null;
    return (
        <nav
            aria-label={label}
            className="flex flex-wrap items-center justify-end gap-2"
        >
            <span className="text-sm text-muted-foreground">Page {page}</span>
            {page > 1 && (
                <Button asChild variant="outline" size="sm">
                    <Link preserveScroll href={href(page - 1)}>
                        Previous page
                    </Link>
                </Button>
            )}
            {page * size < total && (
                <Button asChild variant="outline" size="sm">
                    <Link preserveScroll href={href(page + 1)}>
                        Next page
                    </Link>
                </Button>
            )}
        </nav>
    );
}

export default function ProductionDashboard({
    manager,
    accessState,
    zoneName,
    week,
    weekEnd,
    currentWeek,
    previousWeek,
    nextWeek,
    filters,
    pageSize,
    summary,
    results = [],
    total = 0,
    workers = [],
    workerTotal = 0,
    zones = [],
    zoneTotal = 0,
    zoneOptions = [],
}: ProductionDashboardProps & { manager: boolean }) {
    const dashboard = manager ? managerDashboard : supervisorDashboard;
    const detail = manager ? managerItem : supervisorItem;
    const weekQuery = { week, zone: filters.zone ?? undefined };
    const size = pageSize;
    const url = (page: string, value: number) =>
        dashboard.url({ query: { ...filters, week, [page]: value } });
    const labels = {
        unavailable:
            'Production monitoring is unavailable until the database update is applied.',
        restricted: manager
            ? 'An active Manager profile is required to view production records.'
            : 'An active Supervisor profile is required to view production records.',
        unassigned: 'No active zone is assigned to you today.',
        conflict:
            'Zone assignments overlap. Production records are unavailable until the assignments are corrected.',
    };
    function search(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        const entries = new FormData(event.currentTarget);
        const query = Object.fromEntries(
            [...entries.entries()].flatMap(([name, value]) =>
                typeof value === 'string' && value.trim() !== ''
                    ? [[name, value.trim()]]
                    : [],
            ),
        );
        router.get(
            dashboard.url(),
            { ...query, ...weekQuery },
            { preserveScroll: true },
        );
    }
    return (
        <div className="mx-auto max-w-7xl space-y-6">
            <Head title="Production dashboard" />
            <header className="flex flex-wrap justify-between gap-3">
                <div>
                    <h1 className="text-2xl font-bold text-brand-blue sm:text-3xl">
                        Production dashboard
                    </h1>
                    {accessState === 'authorized' && (
                        <p className="mt-1 text-sm text-muted-foreground">
                            {zoneName ?? 'All zones'} · {date(week)} –{' '}
                            {date(weekEnd)}
                        </p>
                    )}
                </div>
                {!manager && accessState === 'authorized' && (
                    <div className="flex flex-wrap gap-2">
                        <Button asChild variant="outline">
                            <Link href={weeklyStock({ query: { week } })}>
                                Weekly Stock
                            </Link>
                        </Button>
                        <Button asChild>
                            <Link
                                href={supervisorDashboard({
                                    query: { week, status: 'completed' },
                                })}
                            >
                                <ClipboardCheck aria-hidden="true" />{' '}
                                Verification queue
                            </Link>
                        </Button>
                    </div>
                )}
            </header>
            {accessState !== 'authorized' || !summary ? (
                <p className="rounded-lg border border-brand-red/40 bg-brand-red-light p-4 text-sm text-brand-red">
                    {accessState === 'authorized'
                        ? 'Production is unavailable.'
                        : labels[accessState]}
                </p>
            ) : (
                <>
                    <nav
                        aria-label="Production weeks"
                        className="flex flex-wrap gap-2"
                    >
                        <Button asChild variant="outline">
                            <Link
                                href={dashboard({
                                    query: { ...weekQuery, week: previousWeek },
                                })}
                            >
                                <ChevronLeft aria-hidden="true" /> Previous week
                            </Link>
                        </Button>
                        <Button asChild variant="outline">
                            <Link
                                href={dashboard({
                                    query: { ...weekQuery, week: currentWeek },
                                })}
                            >
                                Current week
                            </Link>
                        </Button>
                        <Button asChild variant="outline">
                            <Link
                                href={dashboard({
                                    query: { ...weekQuery, week: nextWeek },
                                })}
                            >
                                Next week <ChevronRight aria-hidden="true" />
                            </Link>
                        </Button>
                    </nav>
                    {manager && (
                        <nav
                            aria-label="Production zones"
                            className="flex flex-wrap gap-2"
                        >
                            {[
                                { zone_id: '', zone_name: 'All zones' },
                                ...zoneOptions,
                            ].map((zone) => {
                                const active =
                                    zone.zone_id === (filters.zone ?? '');

                                return (
                                    <Button
                                        asChild
                                        size="sm"
                                        variant={active ? 'default' : 'outline'}
                                        key={zone.zone_id}
                                    >
                                        <Link
                                            href={dashboard({
                                                query: {
                                                    week,
                                                    zone:
                                                        zone.zone_id ||
                                                        undefined,
                                                },
                                            })}
                                            aria-current={
                                                active ? 'page' : undefined
                                            }
                                        >
                                            {zone.zone_name}
                                        </Link>
                                    </Button>
                                );
                            })}
                        </nav>
                    )}
                    {summary.planned === 0 && (
                        <p className="rounded-lg border bg-white p-4 text-sm">
                            No production records for this week and zone.
                        </p>
                    )}
                    <MetricsGrid cards={summaryCards} metrics={summary} />
                    <details className="space-y-3 rounded-lg border p-3" open>
                        <summary className="cursor-pointer font-semibold text-brand-blue">
                            Custody and discrepancies
                        </summary>
                        <MetricsGrid cards={issueCards} metrics={summary} />
                    </details>
                    <section
                        className="space-y-3"
                        aria-labelledby="production-search"
                    >
                        <h2
                            id="production-search"
                            className="text-lg font-semibold text-brand-blue"
                        >
                            StockItems
                        </h2>
                        <p className="text-sm text-muted-foreground">
                            The week and zone set the summary. The other filters
                            apply to the StockItem results.
                        </p>
                        <form
                            onSubmit={search}
                            key={JSON.stringify(filters)}
                            className="grid gap-3 rounded-lg border bg-white p-4 sm:grid-cols-2 xl:grid-cols-4"
                        >
                            <div className="space-y-1">
                                <Label htmlFor="production-week">
                                    Production week
                                </Label>
                                <Input
                                    id="production-week"
                                    value={date(week) + ' – ' + date(weekEnd)}
                                    readOnly
                                />
                            </div>
                            {manager && !filters.zone ? (
                                <div className="space-y-1">
                                    <Label htmlFor="production-zone">
                                        Zone
                                    </Label>
                                    <select
                                        className={selectStyle}
                                        id="production-zone"
                                        name="item_zone"
                                        defaultValue={filters.item_zone ?? ''}
                                    >
                                        <option value="">All zones</option>
                                        {zoneOptions.map((zone) => (
                                            <option
                                                key={zone.zone_id}
                                                value={zone.zone_id}
                                            >
                                                {zone.zone_name}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                            ) : (
                                <div className="space-y-1">
                                    <Label htmlFor="production-zone">
                                        Zone
                                    </Label>
                                    <Input
                                        id="production-zone"
                                        value={zoneName ?? ''}
                                        readOnly
                                    />
                                </div>
                            )}
                            {[
                                ['search', 'Net number', 120],
                                ['worker', 'Outside worker', 160],
                                ['net_type', 'Net Type', 150],
                            ].map(([name, label, length]) => (
                                <div className="space-y-1" key={name}>
                                    <Label htmlFor={'filter-' + name}>
                                        {label}
                                    </Label>
                                    <Input
                                        id={'filter-' + name}
                                        name={String(name)}
                                        maxLength={Number(length)}
                                        defaultValue={
                                            filters[String(name)] ?? ''
                                        }
                                    />
                                </div>
                            ))}
                            {(
                                [
                                    [
                                        'status',
                                        'Manufacturing status',
                                        manufacturingLabels,
                                    ],
                                    ['custody', 'Custody', custodyLabels],
                                    [
                                        'discrepancy',
                                        'Discrepancies',
                                        {
                                            open: 'Open',
                                            resolved: 'Resolved history',
                                            none: 'No discrepancies',
                                        },
                                    ],
                                ] as const
                            ).map(([name, label, options]) => (
                                <div className="space-y-1" key={name}>
                                    <Label htmlFor={'filter-' + name}>
                                        {label}
                                    </Label>
                                    <select
                                        className={selectStyle}
                                        id={'filter-' + name}
                                        name={name}
                                        defaultValue={filters[name] ?? ''}
                                    >
                                        <option value="">All</option>
                                        {Object.entries(options).map(
                                            ([key, text]) => (
                                                <option key={key} value={key}>
                                                    {text}
                                                </option>
                                            ),
                                        )}
                                    </select>
                                </div>
                            ))}
                            <div className="flex flex-wrap gap-2 sm:col-span-2 xl:col-span-4">
                                <Button type="submit">
                                    <Search aria-hidden="true" /> Apply filters
                                </Button>
                                <Button asChild variant="outline">
                                    <Link
                                        href={dashboard({ query: weekQuery })}
                                    >
                                        Clear filters
                                    </Link>
                                </Button>
                            </div>
                        </form>
                        <p className="text-sm text-muted-foreground">
                            {total.toLocaleString()} matching StockItems
                        </p>
                        {results.length === 0 ? (
                            <p className="rounded-lg border bg-white p-4 text-sm">
                                No nets match this view.
                            </p>
                        ) : (
                            <ul className="grid gap-2 lg:grid-cols-2">
                                {results.map((row) => (
                                    <li
                                        key={row.item_id}
                                        className="flex flex-wrap items-center justify-between gap-2 rounded-lg border bg-white p-3"
                                    >
                                        <div className="min-w-0">
                                            <p className="font-semibold break-words text-brand-blue">
                                                {row.unique_net_no} ·{' '}
                                                {row.type_name}
                                            </p>
                                            <p className="text-sm text-muted-foreground">
                                                {row.worker_name} ·{' '}
                                                {row.zone_name}
                                            </p>
                                            <p className="text-sm">
                                                {
                                                    manufacturingLabels[
                                                        row.status
                                                    ]
                                                }{' '}
                                                · {row.progress_percent}% ·{' '}
                                                {custodyLabels[row.custody]}
                                            </p>
                                            {row.open_discrepancies > 0 && (
                                                <p className="text-sm text-brand-red">
                                                    Open discrepancies:{' '}
                                                    {row.open_discrepancies}
                                                </p>
                                            )}
                                        </div>
                                        <Button
                                            asChild
                                            variant="outline"
                                            size="sm"
                                        >
                                            <Link
                                                href={detail(row.item_id)}
                                                aria-label={
                                                    'View ' + row.unique_net_no
                                                }
                                            >
                                                View
                                            </Link>
                                        </Button>
                                    </li>
                                ))}
                            </ul>
                        )}
                        <Pager
                            page={Number(filters.page ?? 1)}
                            total={total}
                            size={size}
                            label="StockItem pages"
                            href={(value) => url('page', value)}
                        />
                    </section>
                    {manager && (
                        <SummaryTable
                            title="Zone comparison"
                            rows={zones}
                            total={zoneTotal}
                            size={size}
                            page={Number(filters.zone_page ?? 1)}
                            href={(value) => url('zone_page', value)}
                            link={(row) =>
                                dashboard.url({ query: { week, zone: row.id } })
                            }
                            zoneComparison
                        />
                    )}
                    <SummaryTable
                        title="Worker production"
                        rows={workers}
                        total={workerTotal}
                        size={size}
                        page={Number(filters.worker_page ?? 1)}
                        href={(value) => url('worker_page', value)}
                        link={(row) =>
                            manager
                                ? dashboard.url({
                                      query: { ...weekQuery, worker: row.name },
                                  })
                                : weeklyItems.url(row.stock_id ?? '')
                        }
                    />
                </>
            )}
        </div>
    );
}

function SummaryTable({
    title,
    rows,
    total,
    size,
    page,
    href,
    link,
    zoneComparison = false,
}: {
    title: string;
    rows: Summary[];
    total: number;
    size: number;
    page: number;
    href: (page: number) => string;
    link: (row: Summary) => string;
    zoneComparison?: boolean;
}) {
    return (
        <section className="space-y-3" aria-label={title}>
            <h2 className="text-lg font-semibold text-brand-blue">{title}</h2>
            {rows.length === 0 ? (
                <p className="text-sm text-muted-foreground">
                    No records to display.
                </p>
            ) : (
                <div className="overflow-x-auto rounded-lg border">
                    <table className="w-full min-w-[41rem] border-collapse text-sm">
                        <thead className="bg-brand-blue text-white">
                            <tr>
                                <th className="p-2 text-left" scope="col">
                                    {zoneComparison ? 'Zone' : 'Worker'}
                                </th>
                                {[
                                    'Planned',
                                    'Allocated',
                                    'Manufactured',
                                    'Remaining',
                                    'Average progress',
                                    'Verified',
                                    'Open issues',
                                ].map((label) => (
                                    <th
                                        className="p-2 text-center"
                                        key={label}
                                        scope="col"
                                    >
                                        {label}
                                    </th>
                                ))}
                            </tr>
                        </thead>
                        <tbody>
                            {rows.map((row) => (
                                <tr
                                    key={row.id}
                                    className="border-b bg-white last:border-b-0"
                                >
                                    <th
                                        className="px-2 py-3 text-left"
                                        scope="row"
                                    >
                                        <Link
                                            href={link(row)}
                                            className="text-brand-blue underline underline-offset-2"
                                        >
                                            {row.name}
                                        </Link>
                                        {row.zone && (
                                            <span className="block text-xs font-normal text-muted-foreground">
                                                {row.zone}
                                            </span>
                                        )}
                                    </th>
                                    {(
                                        [
                                            'planned',
                                            'allocated',
                                            'manufactured',
                                            'remaining',
                                            'averageProgress',
                                            'verified',
                                            'openDiscrepancies',
                                        ] as const
                                    ).map((key) => (
                                        <td
                                            className="p-2 text-center tabular-nums"
                                            key={key}
                                        >
                                            {metricValue(key, row.metrics)}
                                        </td>
                                    ))}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
            <Pager
                page={page}
                total={total}
                size={size}
                label={title + ' pages'}
                href={href}
            />
        </section>
    );
}
