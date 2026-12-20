import { Head, Link, router } from '@inertiajs/react';
import { Eye, Search } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { manufacturingLabels } from '@/components/manufacturing/production-dashboard';
import { Button } from '@/components/ui/button';
import { show as managerDetail } from '@/routes/manager/production-items';
import { index as managerSearch } from '@/routes/manager/stock-history';
import { show as supervisorDetail } from '@/routes/supervisor/production-items';
import { index as supervisorSearch } from '@/routes/supervisor/stock-history';

export const directions = {
    company_to_driver: 'Company to Driver',
    driver_to_worker: 'Driver to Worker',
    worker_to_driver: 'Worker to Driver',
    driver_to_company: 'Driver to company',
};

export const historyCustody = {
    awaiting_dispatch: 'Awaiting dispatch',
    with_driver: 'With Driver',
    with_worker: 'With Worker',
    with_company: 'With company',
    needs_review: 'Needs review',
};

export type HistoryPage<T> = {
    data: T[];
    total: number;
    from: number | null;
    to: number | null;
    prev_page_url: string | null;
    next_page_url: string | null;
};

export type StockHistoryProps = {
    filters: Record<string, string>;
    zones: { zone_id: string; zone_name: string }[];
    results: HistoryPage<{
        item_id: string;
        net: string;
        worker: string;
        type: string;
        zone: string;
        week: string;
        status: keyof typeof manufacturingLabels;
        custody: keyof typeof historyCustody;
        open: number;
        resolved: number;
    }>;
};

const control =
    'min-h-10 w-full rounded-md border border-ash-300 bg-white px-3 text-sm';

export function HistoryPages<T>({
    page,
    label,
}: {
    page: HistoryPage<T>;
    label: string;
}) {
    return (
        <nav aria-label={label} className="flex flex-wrap gap-2">
            {page.prev_page_url && (
                <Button asChild size="sm" variant="outline">
                    <Link href={page.prev_page_url}>Previous page</Link>
                </Button>
            )}
            {page.next_page_url && (
                <Button asChild size="sm" variant="outline">
                    <Link href={page.next_page_url}>Next page</Link>
                </Button>
            )}
        </nav>
    );
}

export default function StockHistory({
    filters,
    zones,
    results,
    manager,
}: StockHistoryProps & { manager: boolean }) {
    const index = manager ? managerSearch : supervisorSearch;
    const show = manager ? managerDetail : supervisorDetail;
    const [fields, setFields] = useState(filters);
    const returnQuery = new URLSearchParams(Object.entries(filters)).toString();
    const update = (key: string, value: string) =>
        setFields((previous) => ({ ...previous, [key]: value }));
    const textField = (
        key: string,
        label: string,
        type = 'search',
        maxLength = 160,
    ) => (
        <label className="grid gap-1 text-sm font-medium">
            {label}
            <input
                name={key}
                className={control}
                type={type}
                maxLength={maxLength}
                value={fields[key] ?? ''}
                onChange={(event) => update(key, event.target.value)}
            />
        </label>
    );
    const selector = (
        key: string,
        label: string,
        options: Record<string, string>,
    ) => (
        <label className="grid gap-1 text-sm font-medium">
            {label}
            <select
                className={control}
                value={fields[key] ?? ''}
                onChange={(event) => update(key, event.target.value)}
            >
                <option value="">All</option>
                {Object.entries(options).map(([value, name]) => (
                    <option key={value} value={value}>
                        {name}
                    </option>
                ))}
            </select>
        </label>
    );
    const submit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        const query = Object.fromEntries(
            Object.entries(fields).filter(
                ([key, value]) => key !== 'page' && value.trim() !== '',
            ),
        );
        if (query.week) {
            const input =
                event.currentTarget.querySelector<HTMLInputElement>(
                    'input[name="week"]',
                );
            if (
                new Date(query.week + 'T00:00:00Z').getUTCDay() !== 1 &&
                input
            ) {
                input.setCustomValidity(
                    'Choose a Monday for the production week.',
                );
                input.reportValidity();
                input.setCustomValidity('');
                return;
            }
        }
        if (query.from && query.to && query.from > query.to) {
            const input =
                event.currentTarget.querySelector<HTMLInputElement>(
                    'input[name="to"]',
                );
            input?.setCustomValidity(
                'Choose an end date on or after the start date.',
            );
            input?.reportValidity();
            input?.setCustomValidity('');
            return;
        }
        router.get(index.url(), query);
    };
    return (
        <section className="mx-auto max-w-6xl space-y-5">
            <Head title="Stock history" />
            <h1 className="text-2xl font-bold text-brand-blue">
                Stock history
            </h1>
            <form
                onSubmit={submit}
                className="space-y-4 rounded-xl border bg-white p-4"
            >
                <div className="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
                    {textField('net', 'Net number', 'search', 120)}
                    {textField('worker', 'Worker')}
                    {textField('week', 'Production week (Monday)', 'date')}
                    {selector(
                        'status',
                        'Manufacturing status',
                        manufacturingLabels,
                    )}
                    {selector('custody', 'Current custody', historyCustody)}
                    {selector('discrepancy', 'Discrepancy', {
                        open: 'Has open',
                        resolved: 'Has resolved',
                        none: 'None recorded',
                    })}
                    {manager &&
                        selector(
                            'zone',
                            'Current worker zone',
                            Object.fromEntries(
                                zones.map(({ zone_id, zone_name }) => [
                                    zone_id,
                                    zone_name,
                                ]),
                            ),
                        )}
                </div>
                <details
                    open={
                        Boolean(
                            filters.direction ||
                            filters.outcome ||
                            filters.driver ||
                            filters.from ||
                            filters.to ||
                            filters.net_type,
                        ) || undefined
                    }
                >
                    <summary className="cursor-pointer text-sm font-medium text-brand-blue">
                        More filters
                    </summary>
                    <div className="mt-3 grid gap-3 md:grid-cols-2 xl:grid-cols-3">
                        {textField('net_type', 'Net type', 'search', 150)}
                        {selector(
                            'direction',
                            'Handover direction',
                            directions,
                        )}
                        {selector('outcome', 'Item outcome', {
                            transferred: 'Transferred',
                            not_transferred: 'Not transferred',
                        })}
                        {textField('driver', 'Assigned Driver')}
                        {textField('from', 'Handover date from', 'date')}
                        {textField('to', 'Handover date through', 'date')}
                    </div>
                </details>
                {(fields.assignment || fields.stock) && (
                    <p className="text-sm">
                        Showing{' '}
                        {fields.assignment
                            ? 'the selected assignment'
                            : 'the selected Stock'}
                        {fields.assignment && fields.stock ? ' and Stock' : ''}.
                    </p>
                )}
                <div className="flex flex-wrap gap-2">
                    <Button type="submit">
                        <Search aria-hidden="true" /> Search
                    </Button>
                    <Button variant="outline" asChild>
                        <Link href={index.url()}>Clear filters</Link>
                    </Button>
                </div>
            </form>
            {results.total === 0 ? (
                <p className="rounded-lg border bg-white p-4 text-sm">
                    No nets match these filters.
                </p>
            ) : (
                <p className="text-sm text-muted-foreground">
                    {results.from ?? 0}–{results.to ?? 0} of {results.total}{' '}
                    nets
                </p>
            )}
            {results.data.length > 0 && (
                <div className="overflow-x-auto rounded-xl border bg-white">
                    <table className="w-full text-sm">
                        <thead className="bg-brand-blue text-white">
                            <tr>
                                {[
                                    'Net number',
                                    'Worker and zone',
                                    'Production week',
                                    'Manufacturing',
                                    'Custody',
                                    'Discrepancies',
                                    'History',
                                ].map((label) => (
                                    <th
                                        key={label}
                                        scope="col"
                                        className="px-3 py-3 text-left font-semibold"
                                    >
                                        {label}
                                    </th>
                                ))}
                            </tr>
                        </thead>
                        <tbody className="divide-y">
                            {results.data.map((item) => (
                                <tr key={item.item_id}>
                                    <td className="px-3 py-2 font-semibold">
                                        {item.net}
                                        <span className="block font-normal text-muted-foreground">
                                            {item.type}
                                        </span>
                                    </td>
                                    <td className="px-3 py-2">
                                        {item.worker}
                                        <span className="block text-muted-foreground">
                                            {item.zone}
                                        </span>
                                    </td>
                                    <td className="px-3 py-2 whitespace-nowrap">
                                        {item.week}
                                    </td>
                                    <td className="px-3 py-2">
                                        {manufacturingLabels[item.status]}
                                    </td>
                                    <td className="px-3 py-2">
                                        {historyCustody[item.custody]}
                                    </td>
                                    <td className="px-3 py-2">
                                        {item.open > 0 && (
                                            <span className="block text-brand-red">
                                                {item.open} open
                                            </span>
                                        )}
                                        {item.resolved > 0 && (
                                            <span className="block">
                                                {item.resolved} resolved
                                            </span>
                                        )}
                                        {item.open + item.resolved === 0 && '—'}
                                    </td>
                                    <td className="px-3 py-2">
                                        <Button
                                            asChild
                                            size="sm"
                                            variant="outline"
                                        >
                                            <Link
                                                aria-label={
                                                    'View history for ' +
                                                    item.net
                                                }
                                                href={show.url(item.item_id, {
                                                    query: {
                                                        history_query:
                                                            returnQuery,
                                                    },
                                                })}
                                            >
                                                <Eye aria-hidden="true" /> View
                                            </Link>
                                        </Button>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
            <HistoryPages page={results} label="Stock history pages" />
        </section>
    );
}
