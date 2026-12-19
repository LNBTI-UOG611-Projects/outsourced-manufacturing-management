import { Head, Link } from '@inertiajs/react';
import {
    JourneyStatus,
    recordedTime,
    scheduledDate,
    type Journey,
} from '@/components/application/driver-journey-card';
import { Button } from '@/components/ui/button';
import { index } from '@/routes/driver/routes';

type Stop = {
    sequence: number | null;
    name: string;
    visitStatus: string | null;
    arrivedAt: string | null;
    departedAt: string | null;
    address?: string;
    latitude?: number | null;
    longitude?: number | null;
};

export default function RouteDetails({
    journey,
    stops,
    warnings,
    today,
}: {
    journey: Journey;
    stops: Stop[];
    warnings: string[];
    today: string;
}) {
    const visitLabels: Record<string, string> = {
        pending: 'Pending',
        arrived: 'Arrived',
        completed: 'Completed',
        skipped: 'Skipped',
    };
    return (
        <div className="grid min-w-0 gap-5">
            <Head title={journey.route_name} />
            <Button
                variant="outline"
                className="min-h-11 justify-self-start"
                asChild
            >
                <Link href={index()}>Back to My Routes</Link>
            </Button>
            <header className="grid gap-2">
                <h1 className="text-2xl font-bold break-words text-brand-blue">
                    {journey.route_name}
                </h1>
                <p className="text-sm text-ash-500">
                    {journey.zone_name} · {scheduledDate(journey.schedule_date)}
                </p>
                <div>
                    <JourneyStatus journey={journey} today={today} />
                </div>
            </header>
            <dl className="grid grid-cols-2 gap-3 rounded-xl border border-ash-200 bg-white p-4 text-sm">
                <div>
                    <dt className="text-ash-500">Assigned vehicle</dt>
                    <dd className="font-semibold break-words">
                        {journey.vehicle_number}
                    </dd>
                </div>
                <div>
                    <dt className="text-ash-500">Saved stops</dt>
                    <dd className="font-semibold">{journey.stop_count}</dd>
                </div>
                {journey.started_at && (
                    <div>
                        <dt className="text-ash-500">Started</dt>
                        <dd>{recordedTime(journey.started_at)}</dd>
                    </div>
                )}
                {journey.finished_at && (
                    <div>
                        <dt className="text-ash-500">Finished</dt>
                        <dd>{recordedTime(journey.finished_at)}</dd>
                    </div>
                )}
            </dl>
            {warnings.length > 0 && (
                <aside
                    aria-label="Journey data warnings"
                    className="rounded-lg bg-brand-red-light p-4 text-sm text-brand-red"
                >
                    <ul className="grid gap-1">
                        {warnings.map((warning) => (
                            <li key={warning}>{warning}</li>
                        ))}
                    </ul>
                </aside>
            )}
            <section className="grid gap-3">
                <h2 className="text-lg font-semibold text-brand-blue">
                    Route stops
                </h2>
                {journey.status === 'scheduled' ||
                journey.status === 'in_progress' ? (
                    <p className="text-sm text-ash-500">
                        Locations reflect current Worker registrations.
                    </p>
                ) : (
                    <p className="text-sm text-ash-500">
                        Historical stop summary. Registered locations are
                        private.
                    </p>
                )}
                <ul className="divide-y divide-ash-200 rounded-xl border border-ash-200 bg-white">
                    {stops.map((stop, displayIndex) => (
                        <li
                            key={displayIndex}
                            className="grid gap-1 p-4 text-sm"
                        >
                            <p className="text-xs font-medium text-ash-500">
                                {stop.sequence === null
                                    ? 'No saved sequence'
                                    : `Saved position ${stop.sequence}`}
                            </p>
                            <h3 className="font-semibold break-words text-brand-blue">
                                {stop.name}
                            </h3>
                            {stop.address !== undefined && (
                                <>
                                    <p className="break-words">
                                        {stop.address}
                                    </p>
                                    {stop.latitude == null ||
                                    stop.longitude == null ? (
                                        <p className="text-brand-red">
                                            Missing registered coordinates
                                        </p>
                                    ) : (
                                        <p className="text-ash-500">
                                            Location available · {stop.latitude}
                                            , {stop.longitude}
                                        </p>
                                    )}
                                </>
                            )}
                            <p>
                                Visit:{' '}
                                <strong>
                                    {stop.visitStatus
                                        ? visitLabels[stop.visitStatus]
                                        : stop.address !== undefined &&
                                            stop.sequence !== null
                                          ? 'Pending'
                                          : 'Not recorded'}
                                </strong>
                            </p>
                            {stop.arrivedAt && (
                                <p>Arrived {recordedTime(stop.arrivedAt)}</p>
                            )}
                            {stop.departedAt && (
                                <p>Departed {recordedTime(stop.departedAt)}</p>
                            )}
                        </li>
                    ))}
                    {!stops.length && (
                        <li className="p-4 text-sm text-ash-500">
                            No stops to display.
                        </li>
                    )}
                </ul>
            </section>
        </div>
    );
}
