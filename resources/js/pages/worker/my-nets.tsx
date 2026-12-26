import { Head, Link, router } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import { Hammer, Search, Flag, Eye } from 'lucide-react';
import SearchOptions from '@/components/accounts/search-options';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import NetManufacturingDialog from '@/components/manufacturing/net-manufacturing-dialog';
import NetProblemDialog from '@/components/manufacturing/net-problem-dialog';
import {
    deliveryWeekRange,
    receiptConfirmationTime,
} from '@/lib/driver-handovers';
import {
    manufacturingFilters,
    manufacturingState,
    manufacturingMessage,
    type ManufacturingNet,
    type ManufacturingSummary,
} from '@/lib/worker-manufacturing';

type Props = {
    available: boolean;
    enabled: boolean;
    filters: {
        week: string;
        status: keyof typeof manufacturingFilters;
        search: string;
    };
    weeks: { start: string; end: string; current: boolean }[];
    summary: ManufacturingSummary | null;
    nets: {
        data: ManufacturingNet[];
        total: number;
        current_page: number;
        last_page: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    } | null;
};

export default function MyNets({
    available,
    enabled,
    filters,
    weeks,
    summary,
    nets,
}: Props) {
    const [search, setSearch] = useState(filters.search);
    const [editing, setEditing] = useState<ManufacturingNet | null>(null);
    const [problem, setProblem] = useState<ManufacturingNet | null>(null);
    function filter(changes: Partial<Props['filters']>) {
        router.get(
            '/worker/my-nets',
            { ...filters, ...changes },
            { preserveState: false, preserveScroll: true },
        );
    }
    function find(event: FormEvent) {
        event.preventDefault();
        filter({ search });
    }
    return (
        <div className="space-y-4 text-brand-blue">
            <Head title="My NETs" />
            <h1 className="flex items-center gap-2 text-2xl font-semibold">
                <Hammer className="size-6" />
                My NETs
            </h1>
            {!available ? (
                <p className="rounded-2xl border border-ash-200 bg-white p-5 text-sm text-ash-600">
                    Manufacturing setup is pending. Your NETs and custody
                    history are preserved.
                </p>
            ) : (
                <>
                    <section className="space-y-3 rounded-2xl border border-ash-200 bg-white p-4">
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <div className="space-y-1">
                                <Label htmlFor="my-nets-week">
                                    Delivery Week
                                </Label>
                                <SearchOptions
                                    id="my-nets-week"
                                    floating
                                    value={filters.week}
                                    placeholder="Select a delivery week"
                                    options={weeks.map((week) => ({
                                        value: week.start,
                                        label: `${week.current ? 'Current · ' : ''}${deliveryWeekRange(week)}`,
                                    }))}
                                    onChange={(week) => filter({ week })}
                                />
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="my-nets-status">
                                    Manufacturing Status
                                </Label>
                                <SearchOptions
                                    id="my-nets-status"
                                    floating
                                    placeholder="All NETs"
                                    value={filters.status}
                                    options={Object.entries(
                                        manufacturingFilters,
                                    ).map(([value, label]) => ({
                                        value,
                                        label,
                                    }))}
                                    onChange={(status) =>
                                        filter({
                                            status: status as Props['filters']['status'],
                                        })
                                    }
                                />
                            </div>
                        </div>
                        <form onSubmit={find} className="flex flex-wrap gap-2">
                            <Label htmlFor="my-nets-search" className="sr-only">
                                Search NET number
                            </Label>
                            <Input
                                id="my-nets-search"
                                value={search}
                                onChange={(event) =>
                                    setSearch(event.target.value)
                                }
                                placeholder="Search NET number"
                                maxLength={120}
                                className="min-w-0 flex-1 basis-40 bg-white"
                            />
                            <Button
                                type="submit"
                                variant="outline"
                                aria-label="Search NETs"
                            >
                                <Search className="size-4" />
                                Search
                            </Button>
                            {(search || filters.search) && (
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={() => {
                                        setSearch('');
                                        filter({ search: '' });
                                    }}
                                >
                                    Clear
                                </Button>
                            )}
                        </form>
                    </section>
                    {summary && (
                        <section
                            aria-label="Stock manufacturing summary"
                            className="space-y-3 rounded-2xl border border-ash-200 bg-white p-4"
                        >
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <h2 className="font-semibold">
                                    {summary.type_names.join(' · ') ||
                                        'Stock summary'}
                                </h2>
                                <span className="text-sm font-semibold">
                                    {summary.average_progress}% received
                                    progress
                                </span>
                            </div>
                            <dl className="grid grid-cols-3 gap-x-3 gap-y-4 text-sm">
                                {[
                                    ['Planned', summary.planned],
                                    ['Received', summary.received],
                                    ['In progress', summary.in_progress],
                                    ['Completed', summary.completed],
                                    ['Verified', summary.verified],
                                    ['Problems', summary.blocked],
                                ].map(([label, count]) => (
                                    <div key={label}>
                                        <dt className="text-xs text-ash-600">
                                            {label}
                                        </dt>
                                        <dd className="mt-1 text-lg font-semibold">
                                            {count}
                                        </dd>
                                    </div>
                                ))}
                            </dl>
                            <div
                                role="progressbar"
                                aria-label="Stock manufacturing progress"
                                aria-valuenow={summary.average_progress}
                                aria-valuemin={0}
                                aria-valuemax={100}
                                className="h-2 overflow-hidden rounded-full bg-ash-100"
                            >
                                <div
                                    className="h-full rounded-full bg-brand-blue"
                                    style={{
                                        width: `${summary.average_progress}%`,
                                    }}
                                />
                            </div>
                        </section>
                    )}
                    {!enabled && (
                        <p className="rounded-lg bg-ash-100 p-3 text-xs text-ash-600">
                            Manufacturing updates are unavailable in this
                            environment. Saved progress is read-only.
                        </p>
                    )}
                    <div className="grid grid-cols-2 gap-3">
                        {nets?.data.map((net) => {
                            const state = manufacturingState(net);
                            return (
                                <article
                                    key={net.item_id}
                                    className="min-w-0 space-y-3 rounded-2xl border border-ash-200 bg-white p-3 sm:p-4"
                                >
                                    <div className="flex flex-col items-start justify-between gap-2 sm:flex-row sm:gap-3">
                                        <div className="min-w-0">
                                            <h2 className="font-mono text-xs font-semibold break-words sm:text-base">
                                                {net.net_number}
                                            </h2>
                                            <p className="mt-1 text-xs break-words text-ash-600">
                                                {net.type_name}
                                            </p>
                                        </div>
                                        <span
                                            className={`max-w-full rounded-md px-2 py-1 text-center text-xs font-medium sm:max-w-[52%] ${net.problems.length || net.status === 'cancelled' || net.status === 'not_manufactured' ? 'bg-brand-red-light text-brand-red' : net.status === 'completed' || net.status === 'verified' ? 'bg-green-50 text-green-700' : 'bg-brand-blue-light text-brand-blue'}`}
                                        >
                                            {state}
                                        </span>
                                    </div>
                                    <div className="flex items-center gap-3">
                                        <div className="h-1.5 flex-1 overflow-hidden rounded-full bg-ash-100">
                                            <div
                                                className="h-full rounded-full bg-brand-blue"
                                                style={{
                                                    width: `${net.progress_percent}%`,
                                                }}
                                            />
                                        </div>
                                        <span className="text-sm font-semibold">
                                            {net.progress_percent}%
                                        </span>
                                    </div>
                                    {net.problems.length > 0 && (
                                        <details className="rounded-lg bg-brand-red-light p-3 text-xs text-brand-red">
                                            <summary className="cursor-pointer font-medium">
                                                Manufacturing Problem Reported —
                                                Awaiting Supervisor Inspection
                                            </summary>
                                            {net.problems.map((issue) => (
                                                <div
                                                    key={issue.id}
                                                    className="mt-2 space-y-1"
                                                >
                                                    <p className="break-words">
                                                        {issue.description}
                                                    </p>
                                                    <p>
                                                        Reported by{' '}
                                                        {issue.reporter_name ??
                                                            'Unknown reporter'}
                                                        {issue.reporter_role &&
                                                            ` (${issue.reporter_role === 'outside_worker' ? 'Worker' : issue.reporter_role === 'supervisor' ? 'Supervisor' : issue.reporter_role.replaceAll('_', ' ')})`}
                                                    </p>
                                                    <p>
                                                        {receiptConfirmationTime(
                                                            issue.reported_at,
                                                        )}
                                                    </p>
                                                    <p>
                                                        Resolution status:{' '}
                                                        {issue.status === 'open'
                                                            ? 'Open — Awaiting Inspection'
                                                            : (issue.status ??
                                                              'Unavailable')}
                                                    </p>
                                                </div>
                                            ))}
                                        </details>
                                    )}
                                    {net.problems.length === 0 && (
                                        <p
                                            className={`text-xs ${net.status === 'completed' || net.status === 'verified' ? 'text-green-800' : 'text-ash-600'}`}
                                        >
                                            {manufacturingMessage(net)}
                                        </p>
                                    )}
                                    <div className="flex flex-wrap gap-2 border-t border-ash-100 pt-3">
                                        <Button
                                            size="sm"
                                            className="h-auto min-h-8 w-full bg-brand-blue px-2 py-2 whitespace-normal text-white hover:bg-brand-blue-hover sm:w-auto sm:px-3"
                                            onClick={() => setEditing(net)}
                                        >
                                            {net.can_update ? (
                                                <Hammer className="size-4" />
                                            ) : (
                                                <Eye className="size-4" />
                                            )}
                                            {net.can_update
                                                ? net.progress_percent === 0
                                                    ? 'Start / Update'
                                                    : 'Update Progress'
                                                : net.can_complete
                                                  ? 'View / Complete'
                                                  : 'View Progress'}
                                        </Button>
                                        {net.can_report && (
                                            <Button
                                                size="sm"
                                                variant="outline"
                                                className="h-auto min-h-8 w-full border-brand-red/30 px-2 py-2 whitespace-normal text-brand-red hover:bg-brand-red-light hover:text-brand-red sm:w-auto sm:px-3"
                                                onClick={() => setProblem(net)}
                                            >
                                                <Flag className="size-4" />
                                                Report Problem
                                            </Button>
                                        )}
                                    </div>
                                </article>
                            );
                        })}
                    </div>
                    {nets?.total === 0 && (
                        <p className="rounded-2xl border border-ash-200 bg-white p-6 text-center text-sm text-ash-600">
                            No received NETs match this delivery week and
                            filter.
                        </p>
                    )}
                    {nets && nets.last_page > 1 && (
                        <nav
                            aria-label="NET pages"
                            className="flex items-center justify-between gap-2 text-sm"
                        >
                            <Button
                                asChild
                                variant="outline"
                                disabled={!nets.prev_page_url}
                            >
                                {nets.prev_page_url ? (
                                    <Link href={nets.prev_page_url}>
                                        Previous
                                    </Link>
                                ) : (
                                    <span>Previous</span>
                                )}
                            </Button>
                            <span>
                                {nets.current_page} / {nets.last_page}
                            </span>
                            <Button
                                asChild
                                variant="outline"
                                disabled={!nets.next_page_url}
                            >
                                {nets.next_page_url ? (
                                    <Link href={nets.next_page_url}>Next</Link>
                                ) : (
                                    <span>Next</span>
                                )}
                            </Button>
                        </nav>
                    )}
                </>
            )}
            {editing && (
                <NetManufacturingDialog
                    key={editing.item_id + ':' + editing.revision}
                    net={editing}
                    onClose={() => setEditing(null)}
                />
            )}
            {problem && (
                <NetProblemDialog
                    key={problem.item_id}
                    net={problem}
                    onClose={() => setProblem(null)}
                />
            )}
        </div>
    );
}
