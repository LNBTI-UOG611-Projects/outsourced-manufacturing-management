import { useEffect } from 'react';
import { receiptConfirmationTime } from '@/lib/driver-handovers';
import { Head, Link, router, useForm, usePoll } from '@inertiajs/react';
import SearchOptions from '@/components/accounts/search-options';
import JourneyStartSlider from '@/components/application/journey-start-slider';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { deliveryDate, deliveryWeekRange } from '@/lib/driver-handovers';
import { useDriverRouteSelection } from '@/hooks/use-driver-route-selection';
import type {
    DriverJourneyFilters,
    DriverJourneyProps,
} from '@/types/driver-journey';
import { cn } from '@/lib/utils';

export default function DriverRoutes({
    filters,
    routes,
    selectedRoute,
    stops,
    periods,
    previousWeeks,
}: DriverJourneyProps) {
    useDriverRouteSelection(filters);
    const form = useForm({ confirmed: true });
    const { start: startPolling, stop: stopPolling } = usePoll(
        15000,
        { only: ['selectedRoute', 'stops', 'routes'] },
        { background: 'pause', autoStart: false },
    );
    const hasLiveJourney = selectedRoute
        ? selectedRoute.status !== 'completed'
        : routes.some((r) => r.status !== 'completed');
    useEffect(() => {
        if (hasLiveJourney) startPolling();
        else stopPolling();
        return stopPolling;
    }, [hasLiveJourney, startPolling, stopPolling]);
    function select(changes: Partial<DriverJourneyFilters>) {
        router.get(
            '/driver/routes',
            { ...filters, ...changes },
            { preserveState: false, preserveScroll: true },
        );
    }
    return (
        <div className="space-y-4 pb-28">
            <Head title="Routes" />
            <h1 className="text-2xl font-semibold text-brand-blue">Routes</h1>
            <div className="space-y-4 rounded-2xl border border-ash-200 bg-white p-4">
                <div
                    className="grid grid-cols-2 gap-2 md:grid-cols-4"
                    role="group"
                    aria-label="Delivery week"
                >
                    {(
                        [
                            ['previous', 'Previous Weeks'],
                            ['current', 'Current Week'],
                            ['upcoming', 'Upcoming Week'],
                            ['all', 'All Weeks'],
                        ] as const
                    ).map(([value, label]) => {
                        const ranges =
                            value === 'previous'
                                ? previousWeeks
                                      .filter(
                                          (p) =>
                                              p.start === filters.week_start ||
                                              !filters.week_start,
                                      )
                                      .slice(0, 1)
                                : value === 'all'
                                  ? []
                                  : Object.values(periods).map((p) => p[value]);
                        return (
                            <Button
                                key={value}
                                variant="outline"
                                aria-pressed={filters.week === value}
                                onClick={() =>
                                    select({
                                        week: value,
                                        week_start: '',
                                        assignment: '',
                                    })
                                }
                                className={cn(
                                    'h-auto min-h-16 min-w-0 flex-col gap-1 px-2 py-3 whitespace-normal',
                                    filters.week === value
                                        ? 'border-brand-blue bg-brand-blue text-white hover:bg-brand-blue-hover hover:text-white dark:hover:bg-brand-blue-hover'
                                        : 'bg-white text-brand-blue hover:bg-brand-blue-light',
                                )}
                            >
                                <span>{label}</span>
                                <span className="text-[11px] font-normal opacity-80">
                                    {[
                                        ...new Set(
                                            ranges.map(deliveryWeekRange),
                                        ),
                                    ].join(' / ') ||
                                        (value === 'all'
                                            ? 'Every week'
                                            : value === 'previous'
                                              ? 'No previous weeks'
                                              : 'No approved routes')}
                                </span>
                            </Button>
                        );
                    })}
                </div>
                {filters.week === 'previous' && (
                    <div className="space-y-1">
                        <Label htmlFor="driver-history-week">
                            Previous delivery week
                        </Label>
                        <SearchOptions
                            id="driver-history-week"
                            floating
                            value={filters.week_start}
                            placeholder={
                                previousWeeks.length
                                    ? 'Select previous week'
                                    : 'No previous weeks'
                            }
                            options={previousWeeks.map((p) => ({
                                value: p.start,
                                label: deliveryWeekRange(p),
                            }))}
                            onChange={(week_start) =>
                                select({ week_start, assignment: '' })
                            }
                        />
                    </div>
                )}
                <div className="space-y-1">
                    <Label htmlFor="driver-approved-route">
                        Approved Route
                    </Label>
                    <SearchOptions
                        id="driver-approved-route"
                        floating
                        value={filters.assignment}
                        placeholder="Select a route"
                        options={routes.map((r) => ({
                            value: r.assign_id,
                            label: `${r.route_name} - ${deliveryDate(r.schedule_date)} - ${r.vehicle_number}`,
                        }))}
                        onChange={(assignment) => select({ assignment })}
                    />
                </div>
                {!routes.length && (
                    <p className="text-sm text-ash-500">
                        No approved routes for this delivery week.
                    </p>
                )}
            </div>
            {!selectedRoute ? (
                <p className="rounded-2xl border border-ash-200 bg-white p-6 text-center text-sm text-ash-600">
                    Select an approved route to view its stops.
                </p>
            ) : (
                <>
                    <header className="space-y-2 rounded-2xl border border-ash-200 bg-white p-4">
                        <h2 className="font-semibold text-brand-blue">
                            {selectedRoute.route_name}
                        </h2>
                        <p className="text-sm text-ash-600">
                            {deliveryDate(selectedRoute.schedule_date)} /{' '}
                            {selectedRoute.vehicle_number}
                        </p>
                        <span className="inline-flex rounded-full bg-brand-blue-light px-3 py-1 text-xs font-medium text-brand-blue">
                            {selectedRoute.status === 'in_progress'
                                ? 'In Progress'
                                : selectedRoute.status === 'completed'
                                  ? 'Completed'
                                  : 'Scheduled'}
                        </span>
                        <p className="text-sm">
                            {selectedRoute.completed_stops} / {stops.length}{' '}
                            stops completed
                        </p>
                    </header>
                    {selectedRoute.status === 'completed' && (
                        <section className="space-y-3 rounded-2xl border border-ash-200 bg-white p-4 text-sm">
                            <p>
                                Started ?{' '}
                                {receiptConfirmationTime(
                                    selectedRoute.started_at ?? null,
                                )}
                            </p>
                            <p>
                                Finished ?{' '}
                                {receiptConfirmationTime(
                                    selectedRoute.finished_at ?? null,
                                )}{' '}
                                ? Asia/Colombo
                            </p>
                            <Button
                                asChild
                                className="bg-brand-blue text-white hover:bg-brand-blue-hover"
                            >
                                <Link
                                    href={
                                        '/driver/routes/' +
                                        selectedRoute.assign_id +
                                        '/map?' +
                                        new URLSearchParams({
                                            week: filters.week,
                                            week_start: filters.week_start,
                                        })
                                    }
                                >
                                    View Completed Route
                                </Link>
                            </Button>
                        </section>
                    )}
                    <ol className="space-y-3">
                        {stops.map((stop) => (
                            <li
                                key={stop.stop_id}
                                className={cn(
                                    'flex items-start gap-3 rounded-2xl border bg-white p-4',
                                    selectedRoute.current_stop === stop.stop_id
                                        ? 'border-brand-blue'
                                        : 'border-ash-200',
                                )}
                            >
                                <span className="flex size-9 shrink-0 items-center justify-center rounded-full bg-brand-blue-light font-semibold text-brand-blue">
                                    {stop.stop_sequence}
                                </span>
                                <div className="min-w-0">
                                    <h3 className="font-semibold break-words text-brand-blue">
                                        {stop.worker_name}
                                    </h3>
                                    <p className="mt-1 text-xs text-ash-500">
                                        Receipt: {stop.receipt_status}
                                    </p>
                                    <p className="mt-1 text-xs text-brand-blue">
                                        {stop.status === 'arrived'
                                            ? 'Arrived'
                                            : selectedRoute.current_stop ===
                                                stop.stop_id
                                              ? 'Current stop'
                                              : stop.status === 'completed'
                                                ? 'Completed'
                                                : 'Pending'}
                                    </p>
                                </div>
                            </li>
                        ))}
                    </ol>
                    {Object.values(form.errors).map((error) => (
                        <p
                            key={error}
                            role="alert"
                            className="text-sm text-brand-red"
                        >
                            {error}
                        </p>
                    ))}
                    {(selectedRoute.status === 'scheduled' ||
                        selectedRoute.status === 'in_progress') && (
                        <div className="fixed inset-x-0 bottom-[calc(4rem+max(0.5rem,env(safe-area-inset-bottom)))] z-20 border-t border-ash-200 bg-white/95 p-3 backdrop-blur-sm">
                            <div className="mx-auto max-w-3xl">
                                {selectedRoute.status === 'in_progress' ? (
                                    <Button
                                        asChild
                                        className="h-12 w-full bg-brand-blue text-white hover:bg-brand-blue-hover dark:hover:bg-brand-blue-hover"
                                    >
                                        <Link
                                            href={
                                                `/driver/routes/${selectedRoute.assign_id}/map?` +
                                                new URLSearchParams({
                                                    week: filters.week,
                                                    week_start:
                                                        filters.week_start,
                                                })
                                            }
                                        >
                                            Open Route Map
                                        </Link>
                                    </Button>
                                ) : (
                                    <>
                                        <JourneyStartSlider
                                            ready={
                                                selectedRoute.can_start === true
                                            }
                                            processing={form.processing}
                                            onStart={() => {
                                                if (!form.processing)
                                                    form.post(
                                                        `/driver/routes/${selectedRoute.assign_id}/start?` +
                                                            new URLSearchParams(
                                                                {
                                                                    week: filters.week,
                                                                    week_start:
                                                                        filters.week_start,
                                                                },
                                                            ),
                                                        {
                                                            preserveScroll: true,
                                                        },
                                                    );
                                            }}
                                        />
                                        {!selectedRoute.can_start && (
                                            <p className="mt-1 text-center text-xs text-ash-500">
                                                Today's eligible route and
                                                finalized Company receipts are
                                                required.
                                            </p>
                                        )}
                                    </>
                                )}
                            </div>
                        </div>
                    )}
                </>
            )}
        </div>
    );
}
