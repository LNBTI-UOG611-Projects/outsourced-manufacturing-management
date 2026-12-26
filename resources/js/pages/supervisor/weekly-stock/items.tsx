import { Head, Link } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { show as productionItem } from '@/routes/supervisor/production-items';

const statuses = {
    planned: 'Planned',
    in_progress: 'In progress',
    completed: 'Completed',
    cancelled: 'Cancelled',
    verified: 'Verified',
    partially_completed: 'Partially completed',
    not_manufactured: 'Not manufactured',
};

const stockStatuses = {
    planned: 'Planned',
    nets_assigned: 'NETs assigned',
    in_progress: 'In progress',
    completed: 'Completed',
    cancelled: 'Cancelled',
};

type Props = {
    stock: {
        worker_name: string;
        zone_name: string;
        week_start_date: string;
        planned_quantity: number;
        status: keyof typeof stockStatuses;
    };
    breakdown: { net_type_id: string; type_name: string; item_count: number }[];
    items: {
        data: {
            item_id: string;
            unique_net_no: string;
            type_name: string;
            applied_unit_price: string;
            status: keyof typeof statuses;
            progress_percent: number;
        }[];
        total: number;
        current_page: number;
        last_page: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    remainingQuantity: number;
    backUrl: string;
    allocationUrl: string | null;
};

const weekFormat = new Intl.DateTimeFormat('en-GB', {
    dateStyle: 'medium',
    timeZone: 'UTC',
});

export default function WeeklyStockItems({
    stock,
    breakdown,
    items,
    remainingQuantity,
    backUrl,
    allocationUrl,
}: Props) {
    return (
        <div className="mx-auto max-w-6xl space-y-6">
            <Head title="StockItems" />
            <Button asChild variant="ghost" className="-ml-3">
                <Link href={backUrl}>
                    <ArrowLeft aria-hidden="true" /> Weekly Stock
                </Link>
            </Button>
            <header className="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h1 className="text-2xl font-bold tracking-tight text-brand-blue sm:text-3xl">
                        StockItems
                    </h1>
                    <p className="mt-1 text-muted-foreground">
                        {stock.worker_name} · {stock.zone_name} · Week of{' '}
                        <time dateTime={stock.week_start_date}>
                            {weekFormat.format(
                                new Date(stock.week_start_date + 'T00:00:00Z'),
                            )}
                        </time>
                    </p>
                </div>
                <Badge variant="outline">{stockStatuses[stock.status]}</Badge>
            </header>
            <dl className="grid grid-cols-3 divide-x rounded-lg border bg-card text-card-foreground">
                {[
                    ['Planned', stock.planned_quantity],
                    ['Created', items.total],
                    ['Remaining', remainingQuantity],
                ].map(([label, quantity]) => (
                    <div key={label} className="px-4 py-3">
                        <dt className="text-sm text-muted-foreground">
                            {label}
                        </dt>
                        <dd className="mt-1 text-lg font-semibold tabular-nums">
                            {quantity.toLocaleString('en-LK')}
                        </dd>
                    </div>
                ))}
            </dl>
            {items.total === 0 ? (
                <div className="space-y-3 rounded-lg border bg-card px-4 py-8 text-center">
                    <p className="text-muted-foreground">
                        No StockItems have been created for this Stock.
                    </p>
                    {allocationUrl && (
                        <Button asChild variant="outline">
                            <Link href={allocationUrl}>
                                Review allocation options
                            </Link>
                        </Button>
                    )}
                </div>
            ) : (
                <>
                    <section
                        aria-labelledby="net-type-breakdown"
                        className="space-y-2"
                    >
                        <h2
                            id="net-type-breakdown"
                            className="font-semibold text-brand-blue"
                        >
                            Net Type breakdown
                        </h2>
                        <ul className="flex flex-wrap gap-2">
                            {breakdown.map((type) => (
                                <li key={type.net_type_id}>
                                    <Badge variant="outline">
                                        {type.type_name} · {type.item_count}
                                    </Badge>
                                </li>
                            ))}
                        </ul>
                    </section>
                    <div className="overflow-x-auto rounded-lg border bg-card text-card-foreground">
                        <table className="w-full min-w-[34rem] text-sm">
                            <caption className="sr-only">
                                StockItems for {stock.worker_name}
                            </caption>
                            <thead className="bg-brand-blue text-white">
                                <tr>
                                    {[
                                        'Net number',
                                        'Net Type',
                                        'Applied rate (LKR)',
                                        'Status',
                                        'Progress',
                                    ].map((heading) => (
                                        <th
                                            key={heading}
                                            scope="col"
                                            className="px-4 py-3 text-left font-semibold"
                                        >
                                            {heading}
                                        </th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {items.data.map((item) => (
                                    <tr key={item.item_id}>
                                        <th
                                            scope="row"
                                            className="px-4 py-3 text-left font-medium [overflow-wrap:anywhere] tabular-nums"
                                        >
                                            {stock.status === 'cancelled' ? (
                                                item.unique_net_no
                                            ) : (
                                                <Link
                                                    className="text-brand-blue underline underline-offset-2"
                                                    href={productionItem(
                                                        item.item_id,
                                                    )}
                                                >
                                                    {item.unique_net_no}
                                                </Link>
                                            )}
                                        </th>
                                        <td className="px-4 py-3 [overflow-wrap:anywhere]">
                                            {item.type_name}
                                        </td>
                                        <td className="px-4 py-3 tabular-nums">
                                            {item.applied_unit_price}
                                        </td>
                                        <td className="px-4 py-3">
                                            <Badge variant="outline">
                                                {statuses[item.status]}
                                            </Badge>
                                        </td>
                                        <td className="px-4 py-3 tabular-nums">
                                            {item.progress_percent}%
                                        </td>
                                    </tr>
                                ))}
                                {items.data.length === 0 && (
                                    <tr>
                                        <td
                                            colSpan={5}
                                            className="px-4 py-8 text-center text-muted-foreground"
                                        >
                                            No StockItems on this page.
                                        </td>
                                    </tr>
                                )}
                            </tbody>
                        </table>
                    </div>
                    {items.last_page > 1 && (
                        <nav
                            aria-label="StockItem pages"
                            className="flex items-center justify-end gap-3"
                        >
                            {items.prev_page_url && (
                                <Button asChild variant="outline">
                                    <Link href={items.prev_page_url}>
                                        Previous
                                    </Link>
                                </Button>
                            )}
                            <span className="text-sm text-muted-foreground">
                                Page {items.current_page} of {items.last_page}
                            </span>
                            {items.next_page_url && (
                                <Button asChild variant="outline">
                                    <Link href={items.next_page_url}>Next</Link>
                                </Button>
                            )}
                        </nav>
                    )}
                </>
            )}
        </div>
    );
}
