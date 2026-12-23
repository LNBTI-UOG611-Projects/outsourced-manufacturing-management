import { Head, Link, usePage } from '@inertiajs/react';
import PendingStockReceipts from '@/components/application/pending-stock-receipts';
import DriverJourneyCard, {
    scheduledDate,
    type Journey,
} from '@/components/application/driver-journey-card';
import { Button } from '@/components/ui/button';
import { index } from '@/routes/driver/routes';

export default function Dashboard({
    today,
    counts,
    todayJourneys,
    upcoming,
    priority,
}: {
    today: string;
    counts: { today: number; upcoming: number; active: number };
    todayJourneys: Journey[];
    upcoming: Journey | null;
    priority: Journey | null;
}) {
    const { auth } = usePage().props;
    return (
        <div className="grid gap-6">
            <Head title="Driver dashboard" />
            <PendingStockReceipts />
            <header className="grid gap-1">
                <h1 className="text-2xl font-bold text-brand-blue">
                    Driver dashboard
                </h1>
                <p className="text-ash-500">Hello, {auth.user?.name}</p>
            </header>
            <dl className="grid grid-cols-2 gap-3">
                <div className="rounded-lg border border-ash-200 bg-white p-3">
                    <dt className="text-sm text-ash-500">
                        Today, excluding cancelled
                    </dt>
                    <dd className="text-xl font-semibold text-brand-blue">
                        {counts.today}
                    </dd>
                </div>
                <div className="rounded-lg border border-ash-200 bg-white p-3">
                    <dt className="text-sm text-ash-500">
                        Scheduled after today
                    </dt>
                    <dd className="text-xl font-semibold text-brand-blue">
                        {counts.upcoming}
                    </dd>
                </div>
            </dl>
            {counts.active > 1 && (
                <p
                    role="alert"
                    className="rounded-lg bg-brand-red-light p-3 text-brand-red"
                >
                    Multiple journeys are recorded as in progress. Contact your
                    Supervisor to verify the correct journey.
                </p>
            )}
            <section className="grid gap-2">
                <h2 className="text-lg font-semibold text-brand-blue">
                    {priority?.status === 'in_progress'
                        ? 'In progress'
                        : 'Next journey'}
                </h2>
                {priority ? (
                    <DriverJourneyCard journey={priority} today={today} />
                ) : (
                    <p className="text-ash-500">
                        You have no current or upcoming scheduled journeys.
                    </p>
                )}
            </section>
            <section className="grid gap-2">
                <h2 className="text-lg font-semibold text-brand-blue">
                    Today's assignments
                </h2>
                {todayJourneys.map((journey) =>
                    journey.assign_id === priority?.assign_id ? (
                        <p
                            key={journey.assign_id}
                            className="text-sm text-ash-500"
                        >
                            {journey.route_name} is shown above.
                        </p>
                    ) : (
                        <DriverJourneyCard
                            key={journey.assign_id}
                            journey={journey}
                            today={today}
                        />
                    ),
                )}
                {!todayJourneys.length && (
                    <p className="text-ash-500">
                        No non-cancelled journeys scheduled for today.
                    </p>
                )}
                {counts.today > todayJourneys.length && (
                    <p className="text-sm text-ash-500">
                        Showing the first {todayJourneys.length}. Open My Routes
                        to see the full list.
                    </p>
                )}
            </section>
            {upcoming && upcoming.assign_id !== priority?.assign_id && (
                <section className="grid gap-2">
                    <h2 className="text-lg font-semibold text-brand-blue">
                        Upcoming
                    </h2>
                    <p className="text-sm">
                        {upcoming.route_name} ·{' '}
                        {scheduledDate(upcoming.schedule_date)}
                    </p>
                </section>
            )}
            <Button
                variant="outline"
                className="min-h-11 justify-self-start text-brand-blue"
                asChild
            >
                <Link href={index()}>My Routes</Link>
            </Button>
        </div>
    );
}
