import { Head, Link, router, useForm } from '@inertiajs/react';
import {
    ArrowRight,
    ArrowLeft,
    ArrowUpFromLine,
    CalendarDays,
    PackageCheck,
    Search,
    X,
} from 'lucide-react';
import { useEffect, useState, type FormEvent } from 'react';
import PendingStockReceipts, {
    type ReceiptOffer,
} from '@/components/application/pending-stock-receipts';
import {
    Transfer,
    VisitDialog,
    type Net,
} from '@/components/manufacturing/distribution-workspace';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogHeader,
    DialogTitle,
    DialogDescription,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { cn } from '@/lib/utils';
import { deliveryDate, driverHandoverStatus } from '@/lib/driver-handovers';
import { show as journey } from '@/routes/driver/routes';
import { index } from '@/routes/driver/stock-route';

type Filters = {
    week: string;
    week_start: string;
    direction: 'receive' | 'deliver';
    search: string;
    assignment: string;
    stock: string;
};
type Card = {
    stock_id: string;
    assignment_id: string;
    worker_name: string;
    employee_code: string;
    route_name: string;
    schedule_date: string;
    type_name: string;
    total: number;
    received: number;
    missing: number;
    withDriver: number;
    delivered: number;
    awaitingWorker: number;
    pendingOffers: ReceiptOffer[];
    deliveryItems: Net[];
    visit_id: string | null;
    journey_status: string;
    canArrive: boolean;
    canDepart: boolean;
    stop: {
        stop_id: string;
        visit_id: string | null;
        worker_name: string;
        stop_sequence: number;
        status: 'pending' | 'arrived' | 'completed' | 'skipped';
    };
};
type Props = {
    filters: Filters;
    previousWeeks: { start: string; end: string }[];
    today: string;
    stocks: {
        data: Card[];
        current_page: number;
        last_page: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
};

export default function DriverHandovers({
    filters,
    previousWeeks,
    stocks,
    today,
}: Props) {
    const form = useForm(filters);
    const [section, setSection] = useState<'delivery' | 'collection'>(
        'delivery',
    );
    // The receipt view already includes both stages of the outward journey.
    useEffect(() => {
        if (filters.direction === 'deliver') {
            router.get(
                index.url(),
                { ...filters, direction: 'receive' },
                {
                    replace: true,
                    preserveScroll: true,
                },
            );
        }
    }, [filters]);
    const [offering, setOffering] = useState<Card | null>(null);
    const [visit, setVisit] = useState<{
        card: Card;
        action: 'arrive' | 'depart';
    } | null>(null);
    const navigation = {
        week: filters.week,
        week_start: filters.week_start,
        direction: 'receive',
        search: filters.search,
        workspace: 'handovers',
    };
    function apply(changes: Partial<Filters> = {}) {
        router.get(
            index.url(),
            { ...form.data, ...changes, direction: 'receive' },
            { preserveScroll: true, preserveState: false },
        );
    }
    function search(event: FormEvent) {
        event.preventDefault();
        apply();
    }
    return (
        <div className="space-y-4">
            <Head title="Handovers" />
            <header className="space-y-1">
                <h1 className="text-2xl font-semibold tracking-tight text-brand-blue">
                    Handovers
                </h1>
                <p className="text-sm text-ash-600">
                    Check NETs received from Company, then offer them to the
                    Worker. Every transfer requires receiver confirmation.
                </p>
                <p className="text-xs text-ash-500">
                    Sri Lanka business date: {deliveryDate(today)}
                </p>
            </header>
            <form
                onSubmit={search}
                className="space-y-3 rounded-2xl border border-ash-200 bg-white p-4"
            >
                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <div className="space-y-1.5">
                        <Label
                            htmlFor="handover-week"
                            className="text-sm text-brand-blue"
                        >
                            Delivery week
                        </Label>
                        <select
                            id="handover-week"
                            value={form.data.week}
                            onChange={(event) =>
                                apply({
                                    week: event.target.value,
                                    week_start: '',
                                })
                            }
                            className="min-h-11 w-full rounded-lg border border-ash-200 bg-white px-3 text-sm text-brand-blue"
                        >
                            <option value="current">Current Week</option>
                            <option value="upcoming">Next Week</option>
                            <option value="previous">Previous Weeks</option>
                            <option value="all">All Weeks</option>
                        </select>
                    </div>
                    {filters.week === 'previous' && (
                        <div className="space-y-1.5">
                            <Label
                                htmlFor="handover-history-week"
                                className="text-sm text-brand-blue"
                            >
                                Previous delivery week
                            </Label>
                            <select
                                id="handover-history-week"
                                value={form.data.week_start}
                                disabled={previousWeeks.length === 0}
                                onChange={(event) =>
                                    apply({ week_start: event.target.value })
                                }
                                className="min-h-11 w-full rounded-lg border border-ash-200 bg-white px-3 text-sm text-brand-blue"
                            >
                                {previousWeeks.length === 0 && (
                                    <option value="">No previous weeks</option>
                                )}
                                {previousWeeks.map((week) => (
                                    <option key={week.start} value={week.start}>
                                        Week of {deliveryDate(week.start)}
                                    </option>
                                ))}
                            </select>
                        </div>
                    )}
                </div>
                <fieldset>
                    <legend className="mb-1.5 text-sm font-medium text-brand-blue">
                        Handover direction
                    </legend>
                    <div className="grid grid-cols-2 gap-1 rounded-xl bg-ash-100 p-1">
                        {(
                            [
                                {
                                    value: 'delivery',
                                    label: 'New Stock Delivery',
                                    icon: ArrowRight,
                                },
                                {
                                    value: 'collection',
                                    label: 'Previous Stock Collection',
                                    icon: ArrowLeft,
                                },
                            ] as const
                        ).map((direction) => (
                            <Button
                                type="button"
                                variant="ghost"
                                key={direction.value}
                                aria-pressed={section === direction.value}
                                onClick={() => setSection(direction.value)}
                                className={cn(
                                    'h-auto min-h-12 gap-1.5 rounded-lg px-2 py-2 text-xs leading-snug whitespace-normal shadow-none sm:text-sm',
                                    section === direction.value
                                        ? 'bg-brand-blue text-white hover:bg-brand-blue-hover hover:text-white'
                                        : 'bg-white text-brand-blue hover:bg-brand-blue-light hover:text-brand-blue',
                                )}
                            >
                                <direction.icon
                                    aria-hidden="true"
                                    className="size-4 shrink-0"
                                />
                                <span className="min-w-0">
                                    {direction.label}
                                </span>
                            </Button>
                        ))}
                    </div>
                </fieldset>
                <div className="space-y-1.5">
                    <Label
                        htmlFor="handover-worker-search"
                        className="text-sm text-brand-blue"
                    >
                        Worker or NET search
                    </Label>
                    <div className="flex gap-2">
                        <Input
                            id="handover-worker-search"
                            placeholder="Name, employee code or NET number"
                            value={form.data.search}
                            onChange={(event) =>
                                form.setData('search', event.target.value)
                            }
                            maxLength={180}
                            className="min-h-11 min-w-0 border-ash-200 bg-white"
                        />
                        <Button
                            type="submit"
                            aria-label="Apply Worker or NET search"
                            className="min-h-11 shrink-0"
                        >
                            <Search className="size-4" aria-hidden="true" />
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            aria-label="Clear all handover filters"
                            onClick={() =>
                                router.get(
                                    index.url(),
                                    {},
                                    { preserveState: false },
                                )
                            }
                            className="min-h-11 shrink-0 border-ash-200 text-brand-blue"
                        >
                            <X className="size-4" aria-hidden="true" />
                        </Button>
                    </div>
                    {Object.values(form.errors).map((error) => (
                        <p
                            key={error}
                            role="alert"
                            className="text-sm text-brand-red"
                        >
                            {error}
                        </p>
                    ))}
                </div>
            </form>
            {section === 'collection' ? (
                <section
                    aria-label="Previous Stock Collection"
                    className="rounded-2xl border border-ash-200 bg-white p-6 text-center"
                >
                    <span className="inline-flex rounded-full bg-brand-blue-light px-3 py-1 text-xs font-medium text-brand-blue">
                        Coming Soon
                    </span>
                    <h2 className="mt-3 font-semibold text-brand-blue">
                        Previous Stock Collection
                    </h2>
                    <p className="mx-auto mt-2 max-w-md text-sm text-ash-600">
                        Collecting previously manufactured NETs from Workers and
                        returning them to Company will be available later.
                    </p>
                </section>
            ) : (
                <section
                    id="stock-batches"
                    aria-label="Filtered Worker stocks"
                    className="space-y-3"
                >
                    {stocks.data.length === 0 && (
                        <div className="rounded-2xl border border-ash-200 bg-white p-6 text-center">
                            <PackageCheck
                                className="mx-auto mb-3 size-8 text-ash-400"
                                aria-hidden="true"
                            />
                            <h2 className="font-semibold text-brand-blue">
                                No stocks match these filters
                            </h2>
                            <p className="mt-2 text-sm text-ash-600">
                                Company receipts and Worker handovers appear
                                here for your approved routes, including future
                                journeys. Try All Weeks or clear the search.
                            </p>
                        </div>
                    )}
                    {stocks.data.map((card) => {
                        const status = driverHandoverStatus(
                            card,
                            card.awaitingWorker > 0 ? 'deliver' : 'receive',
                        );
                        return (
                            <article
                                key={`${card.assignment_id}-${card.stock_id}`}
                                className="space-y-3 rounded-2xl border border-ash-200 bg-white p-4 sm:p-5"
                            >
                                <header className="flex flex-wrap items-start justify-between gap-2">
                                    <div className="min-w-0 flex-1">
                                        <h2 className="text-base leading-snug font-semibold break-words text-brand-blue">
                                            {card.worker_name}
                                        </h2>
                                        <p className="mt-1 font-mono text-xs text-ash-500">
                                            {card.employee_code}
                                        </p>
                                    </div>
                                    <span
                                        className={cn(
                                            'max-w-full rounded-full px-2.5 py-1 text-xs font-medium',
                                            status === 'Received' ||
                                                status === 'Delivered'
                                                ? 'bg-green-50 text-green-700'
                                                : status === 'Not Received'
                                                  ? 'bg-brand-red-light text-brand-red'
                                                  : 'bg-brand-blue-light text-brand-blue',
                                        )}
                                    >
                                        {status}
                                    </span>
                                </header>
                                <div className="space-y-1 text-sm">
                                    <p className="break-words text-ash-600">
                                        {card.route_name}
                                    </p>
                                    <p className="flex items-center gap-1.5 text-ash-500">
                                        <CalendarDays
                                            className="size-3.5 shrink-0"
                                            aria-hidden="true"
                                        />
                                        {deliveryDate(card.schedule_date)}
                                    </p>
                                    <p className="font-medium break-words text-brand-blue">
                                        {card.type_name || 'NET stock'}
                                    </p>
                                </div>
                                <dl className="grid grid-cols-3 gap-2 rounded-xl bg-ash-50 p-3 text-center">
                                    {[
                                        ['Total NETs', card.total],
                                        ['Verified received', card.received],
                                        ['Missing / pending', card.missing],
                                    ].map(([label, count]) => (
                                        <div key={label}>
                                            <dt className="text-[11px] leading-snug text-ash-600">
                                                {label}
                                            </dt>
                                            <dd className="mt-1 text-lg font-semibold text-brand-blue">
                                                {count}
                                            </dd>
                                        </div>
                                    ))}
                                </dl>
                                <>
                                    {card.pendingOffers.length > 0 ? (
                                        <PendingStockReceipts
                                            providedOffers={card.pendingOffers}
                                            compact
                                        />
                                    ) : (
                                        <p className="text-xs text-ash-600">
                                            {card.missing > 0
                                                ? 'Missing or unoffered NETs remain with Company. A new offer is needed to verify another receipt.'
                                                : 'Company receipt verified. Only verified NETs can be offered to the Worker.'}
                                        </p>
                                    )}
                                </>
                                <div className="space-y-2 border-t border-ash-100 pt-3">
                                    <p className="text-xs text-ash-600">
                                        With you: {card.withDriver} ·
                                        Worker-confirmed: {card.delivered}
                                        {card.awaitingWorker > 0
                                            ? ` · Awaiting Worker verification: ${card.awaitingWorker}`
                                            : ''}
                                    </p>
                                    {card.awaitingWorker > 0 && (
                                        <p className="text-xs font-medium text-brand-blue">
                                            Offered NETs stay in your custody
                                            until the Worker independently
                                            verifies receipt.
                                        </p>
                                    )}
                                    {card.deliveryItems.length > 0 && (
                                        <Button
                                            className="w-full"
                                            onClick={() => setOffering(card)}
                                        >
                                            <ArrowUpFromLine
                                                className="size-4"
                                                aria-hidden="true"
                                            />
                                            Offer NETs to Worker
                                        </Button>
                                    )}
                                    {card.canArrive && (
                                        <Button
                                            variant="outline"
                                            className="w-full border-ash-200 text-brand-blue"
                                            onClick={() =>
                                                setVisit({
                                                    card,
                                                    action: 'arrive',
                                                })
                                            }
                                        >
                                            Record arrival
                                        </Button>
                                    )}
                                    {card.canDepart && (
                                        <Button
                                            variant="outline"
                                            className="w-full border-ash-200 text-brand-blue"
                                            onClick={() =>
                                                setVisit({
                                                    card,
                                                    action: 'depart',
                                                })
                                            }
                                        >
                                            Complete visit
                                        </Button>
                                    )}
                                    {!card.canArrive &&
                                        !card.canDepart &&
                                        card.deliveryItems.length === 0 &&
                                        card.awaitingWorker === 0 && (
                                            <p className="text-xs text-ash-600">
                                                Offering requires today’s
                                                started journey and recorded
                                                arrival at the correct stop.
                                                Existing custody protections
                                                still apply.
                                            </p>
                                        )}
                                    <Link
                                        href={journey.url(card.assignment_id)}
                                        className="inline-flex min-h-11 items-center text-sm font-medium text-brand-blue underline underline-offset-4"
                                    >
                                        Journey details
                                    </Link>
                                </div>
                            </article>
                        );
                    })}
                </section>
            )}
            {section === 'delivery' && stocks.last_page > 1 && (
                <nav
                    aria-label="Handover stock pages"
                    className="flex items-center justify-between gap-2"
                >
                    {stocks.prev_page_url ? (
                        <Button asChild variant="outline">
                            <Link preserveScroll href={stocks.prev_page_url}>
                                Previous
                            </Link>
                        </Button>
                    ) : (
                        <Button variant="outline" disabled>
                            Previous
                        </Button>
                    )}
                    <span className="text-xs text-ash-600">
                        Page {stocks.current_page} of {stocks.last_page}
                    </span>
                    {stocks.next_page_url ? (
                        <Button asChild variant="outline">
                            <Link preserveScroll href={stocks.next_page_url}>
                                Next
                            </Link>
                        </Button>
                    ) : (
                        <Button variant="outline" disabled>
                            Next
                        </Button>
                    )}
                </nav>
            )}
            <Dialog
                open={offering !== null}
                onOpenChange={(open) => {
                    if (!open) setOffering(null);
                }}
            >
                <DialogContent
                    className="application-shell max-h-[90dvh] overflow-y-auto rounded-2xl border-ash-200 bg-white text-soft-black sm:max-w-2xl"
                    overlayClassName="bg-brand-blue/45 backdrop-blur-sm"
                >
                    <DialogHeader>
                        <DialogTitle className="text-brand-blue">
                            Offer NETs to Worker
                        </DialogTitle>
                        <DialogDescription>
                            Select only the verified NETs you are offering.
                            Custody stays with you until the Worker confirms
                            receipt.
                        </DialogDescription>
                    </DialogHeader>
                    {offering && (
                        <Transfer
                            key={`${offering.assignment_id}-${offering.stock_id}`}
                            kind="delivery"
                            assignment={offering.assignment_id}
                            stock={offering.stock_id}
                            items={offering.deliveryItems}
                            visitId={offering.visit_id}
                            navigation={navigation}
                            onSuccess={() => setOffering(null)}
                        />
                    )}
                </DialogContent>
            </Dialog>
            {visit && (
                <VisitDialog
                    assignment={visit.card.assignment_id}
                    stock={visit.card.stock_id}
                    stop={visit.card.stop}
                    action={visit.action}
                    navigation={navigation}
                    onClose={() => setVisit(null)}
                />
            )}
        </div>
    );
}
