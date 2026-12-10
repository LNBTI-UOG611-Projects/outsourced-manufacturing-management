import { Link } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import { show } from '@/routes/driver/routes';

export type Journey = {
    assign_id: string;
    schedule_date: string;
    status: 'scheduled' | 'in_progress' | 'completed' | 'cancelled';
    route_name: string;
    zone_name: string;
    vehicle_number: string;
    stop_count: number;
    started_at?: string | null;
    finished_at?: string | null;
};

export const journeyStatuses = {
    scheduled: 'Scheduled',
    in_progress: 'In progress',
    completed: 'Completed',
    cancelled: 'Cancelled',
};

export function scheduledDate(date: string) {
    return new Intl.DateTimeFormat('en-GB', {
        dateStyle: 'long',
        timeZone: 'UTC',
    }).format(new Date(date + 'T00:00:00Z'));
}

export function recordedTime(timestamp: string) {
    return (
        new Intl.DateTimeFormat('en-GB', {
            dateStyle: 'medium',
            timeStyle: 'short',
            timeZone: 'UTC',
        }).format(new Date(timestamp.replace(' ', 'T'))) + ' UTC'
    );
}

export function JourneyStatus({
    journey,
    today,
}: {
    journey: Journey;
    today: string;
}) {
    const overdue =
        journey.status === 'scheduled' && journey.schedule_date < today;
    return (
        <span
            className={
                overdue
                    ? 'rounded bg-brand-red-light px-2 py-1 text-sm font-medium text-brand-red'
                    : 'rounded bg-brand-blue-light px-2 py-1 text-sm font-medium text-brand-blue'
            }
        >
            {overdue ? 'Scheduled · Overdue' : journeyStatuses[journey.status]}
        </span>
    );
}

export default function DriverJourneyCard({
    journey,
    today,
}: {
    journey: Journey;
    today: string;
}) {
    return (
        <article className="grid min-w-0 gap-3 rounded-xl border border-ash-200 bg-white p-4 text-soft-black">
            <div className="flex flex-wrap items-start justify-between gap-2">
                <h3 className="text-lg font-semibold break-words text-brand-blue">
                    {journey.route_name}
                </h3>
                <JourneyStatus journey={journey} today={today} />
            </div>
            <p className="text-sm break-words text-ash-500">
                {journey.zone_name} · {scheduledDate(journey.schedule_date)}
            </p>
            <p className="text-sm">
                Vehicle <strong>{journey.vehicle_number}</strong> ·{' '}
                {journey.stop_count}{' '}
                {journey.stop_count === 1 ? 'stop' : 'stops'}
            </p>
            <Button
                className="min-h-11 justify-self-start bg-brand-blue text-white hover:bg-brand-blue-hover"
                asChild
            >
                <Link
                    href={show(journey.assign_id)}
                    aria-label={`View route for ${journey.route_name} on ${scheduledDate(journey.schedule_date)}`}
                >
                    View route
                </Link>
            </Button>
        </article>
    );
}
