import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { ClipboardPlus, Eye } from 'lucide-react';
import type { FormEvent } from 'react';
import WeeklyStockBatchForm, {
    type WeeklyStockWorker,
} from '@/components/manufacturing/weekly-stock-batch-form';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { index, items } from '@/routes/supervisor/weekly-stock';
import { show as showAllocation } from '@/routes/supervisor/weekly-stock/allocation';

const stockStatuses = {
    planned: {
        label: 'Planned',
        style: 'border-brand-blue/20 bg-brand-blue-light text-brand-blue',
    },
    in_progress: {
        label: 'In progress',
        style: 'border-amber-200 bg-amber-50 text-amber-800',
    },
    completed: {
        label: 'Completed',
        style: 'border-green-200 bg-green-50 text-green-800',
    },
    cancelled: {
        label: 'Cancelled',
        style: 'border-ash-200 bg-ash-100 text-ash-700',
    },
};

type Filters = {
    outside_worker_id: string | null;
    week_start_date: string | null;
};

type Batch = {
    stock_id: string;
    outside_worker_id: string;
    manageable: boolean;
    allocatable?: boolean;
    worker_name: string;
    zone_name: string;
    week_start_date: string;
    planned_quantity: number;
    status: keyof typeof stockStatuses;
};

type Props = {
    batches: {
        data: Batch[];
        current_page: number;
        last_page: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    filters: Filters;
    zone: string | null;
    assignmentConflict: boolean;
    workers: WeeklyStockWorker[];
    currentWeek: string;
    maxPlannedQuantity: number;
};

const selectClass =
    'h-9 w-full rounded-md border border-input bg-card px-2 text-sm text-card-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none';
const weekFormat = new Intl.DateTimeFormat('en-GB', {
    dateStyle: 'medium',
    timeZone: 'UTC',
});

function WeeklyStockFilters({
    filters,
    workers,
}: Pick<Props, 'filters' | 'workers'>) {
    const form = useForm({
        outside_worker_id: filters.outside_worker_id ?? '',
        week_start_date: filters.week_start_date ?? '',
    });
    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        form.transform((values) =>
            Object.fromEntries(
                Object.entries(values).filter(([, value]) => value !== ''),
            ),
        );
        form.get(index.url(), { preserveScroll: true });
    }

    return (
        <form onSubmit={submit} className="flex flex-wrap items-end gap-3">
            <div className="grid w-40 gap-2">
                <Label htmlFor="stock-week-filter">Production week</Label>
                <Input
                    id="stock-week-filter"
                    type="date"
                    className="bg-card"
                    value={form.data.week_start_date}
                    onChange={(event) =>
                        form.setData(
                            'week_start_date',
                            event.currentTarget.value,
                        )
                    }
                />
            </div>
            <div className="grid w-48 gap-2">
                <Label htmlFor="stock-worker-filter">Outside worker</Label>
                <select
                    id="stock-worker-filter"
                    className={selectClass}
                    value={form.data.outside_worker_id}
                    onChange={(event) =>
                        form.setData(
                            'outside_worker_id',
                            event.currentTarget.value,
                        )
                    }
                >
                    <option value="">All workers</option>
                    {workers.map((worker) => (
                        <option key={worker.user_id} value={worker.user_id}>
                            {worker.name}
                        </option>
                    ))}
                </select>
            </div>
            <Button type="submit" variant="outline" disabled={form.processing}>
                {form.processing ? 'Applying…' : 'Apply filters'}
            </Button>
            {(filters.outside_worker_id || filters.week_start_date) && (
                <Button asChild variant="ghost">
                    <Link href={index()}>Clear filters</Link>
                </Button>
            )}
        </form>
    );
}

export default function WeeklyStock({
    batches,
    filters,
    zone,
    assignmentConflict,
    workers,
    currentWeek,
    maxPlannedQuantity,
}: Props) {
    const hasFilters = filters.outside_worker_id || filters.week_start_date;
    const hasAllocatable = batches.data.some((batch) => batch.allocatable);
    const returnQuery = { ...filters, return_page: batches.current_page };
    const { errors } = usePage<{ errors: { batch?: string } }>().props;
    return (
        <div className="mx-auto max-w-6xl space-y-6">
            <Head title="Weekly Stock" />
            <div className="flex items-center justify-between gap-4">
                <h1 className="text-2xl font-bold tracking-tight text-brand-blue sm:text-3xl">
                    Weekly Stock
                </h1>
                <WeeklyStockBatchForm
                    zone={zone}
                    workers={workers}
                    currentWeek={currentWeek}
                    maxPlannedQuantity={maxPlannedQuantity}
                />
            </div>
            <InputError role="alert" message={errors.batch} />
            {zone === null ? (
                <div className="rounded-lg border bg-card px-5 py-8 text-center text-muted-foreground">
                    {assignmentConflict
                        ? 'Conflicting Supervisor assignments block access to Weekly Stock. Contact a Manager to resolve the conflict.'
                        : 'Weekly Stock requires a current zone assignment. Contact a Manager to review your assignments.'}
                </div>
            ) : (
                <>
                    <p className="text-sm text-muted-foreground">
                        Assigned zone:{' '}
                        <strong className="text-foreground">{zone}</strong>
                    </p>
                    <WeeklyStockFilters
                        key={JSON.stringify(filters)}
                        filters={filters}
                        workers={workers}
                    />
                    <div className="overflow-x-auto rounded-lg border bg-card text-card-foreground">
                        <table
                            className={`w-full table-fixed text-center text-sm ${hasAllocatable ? 'min-w-[52rem]' : 'min-w-[46rem]'}`}
                        >
                            <caption className="sr-only">
                                Weekly stock batches in your authorized zone
                            </caption>
                            <thead className="bg-brand-blue text-white">
                                <tr>
                                    <th
                                        scope="col"
                                        className="px-3 py-3 text-left font-semibold"
                                    >
                                        Outside worker
                                    </th>
                                    <th
                                        scope="col"
                                        className="w-[17%] px-3 py-3 text-left font-semibold"
                                    >
                                        Zone
                                    </th>
                                    <th
                                        scope="col"
                                        className="w-32 px-2 py-3 font-semibold whitespace-nowrap"
                                    >
                                        Production week
                                    </th>
                                    <th
                                        scope="col"
                                        className="w-34 px-2 py-3 font-semibold whitespace-nowrap"
                                    >
                                        Planned quantity
                                    </th>
                                    <th
                                        scope="col"
                                        className="w-26 px-2 py-3 font-semibold"
                                    >
                                        Status
                                    </th>
                                    <th
                                        scope="col"
                                        className={`px-2 py-3 font-semibold ${hasAllocatable ? 'w-50' : 'w-24'}`}
                                    >
                                        StockItems
                                    </th>
                                    <th
                                        scope="col"
                                        className="w-24 px-2 py-3 font-semibold"
                                    >
                                        Actions
                                    </th>
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {batches.data.map((batch) => (
                                    <tr key={batch.stock_id}>
                                        <td
                                            className="truncate px-3 py-2 text-left font-medium"
                                            title={batch.worker_name}
                                        >
                                            {batch.worker_name}
                                        </td>
                                        <td
                                            className="truncate px-3 py-2 text-left"
                                            title={batch.zone_name}
                                        >
                                            {batch.zone_name}
                                        </td>
                                        <td className="px-2 py-2 whitespace-nowrap">
                                            <time
                                                dateTime={batch.week_start_date}
                                            >
                                                {weekFormat.format(
                                                    new Date(
                                                        batch.week_start_date +
                                                            'T00:00:00Z',
                                                    ),
                                                )}
                                            </time>
                                        </td>
                                        <td className="px-2 py-2 whitespace-nowrap tabular-nums">
                                            {batch.planned_quantity.toLocaleString(
                                                'en-LK',
                                            )}
                                        </td>
                                        <td className="px-2 py-2">
                                            <Badge
                                                variant="outline"
                                                className={
                                                    stockStatuses[batch.status]
                                                        .style
                                                }
                                            >
                                                {
                                                    stockStatuses[batch.status]
                                                        .label
                                                }
                                            </Badge>
                                        </td>
                                        <td className="px-2 py-2">
                                            <div className="flex items-center justify-center gap-1.5">
                                                <Button
                                                    asChild
                                                    size="sm"
                                                    variant="outline"
                                                    className="gap-1.5"
                                                >
                                                    <Link
                                                        href={items(
                                                            batch.stock_id,
                                                            {
                                                                query: returnQuery,
                                                            },
                                                        )}
                                                        aria-label={`View StockItems for ${batch.worker_name}`}
                                                    >
                                                        <Eye aria-hidden="true" />
                                                        View
                                                    </Link>
                                                </Button>
                                                {batch.allocatable && (
                                                    <Button
                                                        asChild
                                                        size="sm"
                                                        className="gap-1.5"
                                                    >
                                                        <Link
                                                            href={showAllocation(
                                                                batch.stock_id,
                                                                {
                                                                    query: returnQuery,
                                                                },
                                                            )}
                                                            aria-label={`Allocate StockItems for ${batch.worker_name}`}
                                                        >
                                                            <ClipboardPlus aria-hidden="true" />
                                                            Allocate
                                                        </Link>
                                                    </Button>
                                                )}
                                            </div>
                                        </td>
                                        <td className="px-2 py-2">
                                            {batch.manageable ? (
                                                <WeeklyStockBatchForm
                                                    batch={batch}
                                                    zone={zone}
                                                    workers={workers}
                                                    currentWeek={currentWeek}
                                                    maxPlannedQuantity={
                                                        maxPlannedQuantity
                                                    }
                                                />
                                            ) : (
                                                <>
                                                    <span
                                                        aria-hidden="true"
                                                        className="text-muted-foreground"
                                                    >
                                                        —
                                                    </span>
                                                    <span className="sr-only">
                                                        Editing unavailable
                                                    </span>
                                                </>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                                {batches.data.length === 0 && (
                                    <tr>
                                        <td
                                            colSpan={7}
                                            className="px-4 py-8 text-muted-foreground"
                                        >
                                            {hasFilters
                                                ? 'No weekly batches match your filters.'
                                                : 'No weekly batches have been set up in your zone.'}
                                        </td>
                                    </tr>
                                )}
                            </tbody>
                        </table>
                    </div>
                    {batches.last_page > 1 && (
                        <nav
                            aria-label="Weekly stock pages"
                            className="flex items-center justify-end gap-3"
                        >
                            {batches.prev_page_url && (
                                <Button asChild variant="outline">
                                    <Link href={batches.prev_page_url}>
                                        Previous
                                    </Link>
                                </Button>
                            )}
                            <span className="text-sm text-muted-foreground">
                                Page {batches.current_page} of{' '}
                                {batches.last_page}
                            </span>
                            {batches.next_page_url && (
                                <Button asChild variant="outline">
                                    <Link href={batches.next_page_url}>
                                        Next
                                    </Link>
                                </Button>
                            )}
                        </nav>
                    )}
                </>
            )}
        </div>
    );
}
