import {
    rememberWorkerHandover,
    clearWorkerHandover,
} from '@/lib/worker-handover-intent';
import { receiptConfirmationTime } from '@/lib/driver-handovers';
import { journeyDirections } from '@/lib/journey-directions';
import { Head, Link, useForm, usePoll, usePage } from '@inertiajs/react';
import { ArrowLeft, LocateFixed } from 'lucide-react';
import { lazy, Suspense, useEffect, useRef, useState } from 'react';
import { Button } from '@/components/ui/button';
import CompanyReturnPanel from '@/components/application/company-return-panel';
import {
    Dialog,
    DialogContent,
    DialogHeader,
    DialogTitle,
    DialogDescription,
} from '@/components/ui/dialog';
import {
    arrivalReadingEligible,
    type ArrivalReading,
} from '@/lib/driver-arrival';
import type { DriverJourneyProps } from '@/types/driver-journey';
import { useDriverRouteSelection } from '@/hooks/use-driver-route-selection';
const JourneyMap = lazy(
    () => import('@/components/application/driver-journey-map'),
);
export default function DriverMap({
    selectedRoute,
    stops,
    company,
    filters,
    simulationAllowed,
    companyReturn,
}: DriverJourneyProps) {
    useDriverRouteSelection(filters);
    const { start: startPolling, stop: stopPolling } = usePoll(
        15000,
        { only: ['selectedRoute', 'stops'] },
        { background: 'pause', autoStart: false },
    );
    useEffect(() => {
        if (selectedRoute?.status === 'in_progress') startPolling();
        else stopPolling();
        return stopPolling;
    }, [selectedRoute?.status, startPolling, stopPolling]);
    const [finishOpen, setFinishOpen] = useState(false);
    const finishing = useRef(false);
    const finishForm = useForm({ confirmed: true });
    const [geometry, setGeometry] = useState<[number, number][]>([]);
    const [roadError, setRoadError] = useState('');
    const [attempt, setAttempt] = useState(0);
    const [loadingDirections, setLoadingDirections] = useState(false);
    const driver = usePage<{ auth: { user: { user_id: string } } }>().props.auth
        .user.user_id;
    const [reading, setReading] = useState<ArrivalReading | null>(null);
    const [gpsError, setGpsError] = useState('');
    const [locating, setLocating] = useState(false);
    const [dialog, setDialog] = useState<'gps' | 'simulation' | null>(null);
    const [now, setNow] = useState(Date.now());
    const form = useForm({ confirmed: true });
    const current = stops.find(
        (s) => s.stop_id === selectedRoute?.current_stop,
    );
    const target =
        current?.latitude != null && current.longitude != null
            ? {
                  latitude: Number(current.latitude),
                  longitude: Number(current.longitude),
              }
            : null;
    const eligible = arrivalReadingEligible(reading, target, now);
    useEffect(() => {
        const timer = setInterval(() => setNow(Date.now()), 1000);
        return () => clearInterval(timer);
    }, []);
    useEffect(() => {
        if (
            !selectedRoute ||
            (!selectedRoute.current_stop &&
                selectedRoute.status !== 'completed')
        ) {
            setGeometry([]);
            setRoadError('');
            setLoadingDirections(false);
            return;
        }
        let cancelled = false;
        setRoadError('');
        setGeometry([]);
        setLoadingDirections(true);
        void journeyDirections(
            selectedRoute.assign_id,
            selectedRoute.status === 'completed'
                ? 'completed'
                : selectedRoute.current_stop!,
        )
            .then((coordinates) => {
                if (!cancelled) setGeometry(coordinates);
            })
            .catch((error) => {
                if (!cancelled)
                    setRoadError(
                        error instanceof Error
                            ? error.message
                            : 'Road directions unavailable.',
                    );
            })
            .finally(() => {
                if (!cancelled) setLoadingDirections(false);
            });
        return () => {
            cancelled = true;
        };
    }, [
        selectedRoute?.assign_id,
        selectedRoute?.current_stop,
        selectedRoute?.status,
        attempt,
    ]);
    function locate() {
        if (!navigator.geolocation) {
            setGpsError(
                'GPS is unavailable. Use a supported browser with location permission.',
            );
            return;
        }
        setLocating(true);
        setGpsError('');
        navigator.geolocation.getCurrentPosition(
            (position) => {
                setReading({
                    latitude: position.coords.latitude,
                    longitude: position.coords.longitude,
                    accuracy: position.coords.accuracy,
                    captured_at: new Date(position.timestamp).toISOString(),
                });
                setLocating(false);
                setNow(Date.now());
            },
            () => {
                setLocating(false);
                setGpsError(
                    'Location permission denied or GPS unavailable. Allow access and retry at the Worker location.',
                );
            },
            { enableHighAccuracy: true, timeout: 15000, maximumAge: 0 },
        );
    }
    if (!selectedRoute) return null;
    const allStopsCompleted =
        stops.length > 0 && selectedRoute.completed_stops === stops.length;
    const query = new URLSearchParams({
        week: filters.week,
        week_start: filters.week_start,
        assignment: selectedRoute.assign_id,
    });
    return (
        <div className="min-w-0 space-y-4 text-brand-blue">
            <Head title="Journey Map" />
            <div className="flex items-center gap-3">
                <Button
                    asChild
                    variant="outline"
                    size="icon"
                    className="shrink-0"
                >
                    <Link
                        href={'/driver/routes?' + query}
                        aria-label="Back to Routes"
                    >
                        <ArrowLeft />
                    </Link>
                </Button>
                <div className="min-w-0">
                    <h1 className="text-lg font-semibold break-words">
                        {selectedRoute.route_name}
                    </h1>
                    <p className="text-xs text-ash-600">
                        {selectedRoute.completed_stops} / {stops.length} stops
                        completed
                    </p>
                </div>
            </div>
            <div className="relative isolate h-[clamp(20rem,50dvh,32rem)] min-w-0 overflow-hidden rounded-2xl border border-ash-200 bg-white">
                <Suspense
                    fallback={
                        <div className="flex h-full items-center justify-center">
                            Loading map...
                        </div>
                    }
                >
                    <JourneyMap
                        company={company}
                        stops={stops}
                        current={selectedRoute.current_stop}
                        geometry={geometry}
                        position={reading}
                        onTileError={() =>
                            setRoadError(
                                'Map tiles could not load. Check your connection.',
                            )
                        }
                    />
                </Suspense>
            </div>
            {loadingDirections && (
                <p role="status" className="text-xs text-ash-600">
                    Loading road directions...
                </p>
            )}
            {roadError && (
                <div
                    role="alert"
                    className="rounded-lg border border-brand-red/30 bg-brand-red/5 p-3 text-sm text-brand-red"
                >
                    {roadError}{' '}
                    <button
                        type="button"
                        disabled={loadingDirections}
                        className="underline"
                        onClick={() => setAttempt((a) => a + 1)}
                    >
                        Retry directions
                    </button>
                </div>
            )}
            <section className="space-y-3 rounded-2xl border border-ash-200 bg-white p-4">
                <h2 className="font-semibold">
                    {selectedRoute.status === 'completed'
                        ? 'Journey Completed'
                        : current
                          ? `Stop ${current.stop_sequence}: ${current.worker_name}`
                          : allStopsCompleted
                            ? `All Worker Stops Completed — ${selectedRoute.completed_stops}/${stops.length}`
                            : 'No pending destination'}
                </h2>
                <p className="text-xs text-ash-600">
                    {selectedRoute.status === 'completed'
                        ? 'Read-only route using saved Worker locations.'
                        : allStopsCompleted
                          ? (companyReturn?.totals.with_driver ?? 0) > 0
                              ? `${companyReturn?.totals.with_driver} collected NETs remain with Driver. Return to Company and obtain independent Supervisor receipt.`
                              : 'All delivery stops are complete. Finish this journey when ready.'
                          : current?.status === 'arrived'
                            ? 'Arrival recorded. Continue to NET handover.'
                            : 'Follow the approved stop sequence. Arrival does not complete the stop.'}
                </p>
                {selectedRoute.status === 'completed' && (
                    <dl className="grid gap-3 text-sm sm:grid-cols-2">
                        <div>
                            <dt className="text-ash-600">
                                Started ? Asia/Colombo
                            </dt>
                            <dd>
                                {receiptConfirmationTime(
                                    selectedRoute.started_at ?? null,
                                )}
                            </dd>
                        </div>
                        <div>
                            <dt className="text-ash-600">
                                Finished ? Asia/Colombo
                            </dt>
                            <dd>
                                {receiptConfirmationTime(
                                    selectedRoute.finished_at ?? null,
                                )}
                            </dd>
                        </div>
                    </dl>
                )}
                {allStopsCompleted &&
                    selectedRoute.status === 'in_progress' &&
                    selectedRoute.can_finish === true && (
                        <Button
                            className="w-full bg-emerald-700 text-white hover:bg-emerald-800 dark:hover:bg-emerald-800"
                            onClick={() => setFinishOpen(true)}
                            disabled={finishForm.processing}
                        >
                            Finish Journey
                        </Button>
                    )}
                {companyReturn && allStopsCompleted && (
                    <CompanyReturnPanel
                        data={companyReturn}
                        assignment={selectedRoute.assign_id}
                        canArrive={selectedRoute.status === 'in_progress'}
                        simulationAllowed={simulationAllowed}
                        readOnly={selectedRoute.status === 'completed'}
                    />
                )}
                {Object.values(finishForm.errors).map((error) => (
                    <p
                        key={error}
                        role="alert"
                        className="text-sm text-brand-red"
                    >
                        {error}
                    </p>
                ))}
                {gpsError && (
                    <p role="alert" className="text-xs text-brand-red">
                        {gpsError}
                    </p>
                )}
                {reading && (
                    <p className="text-xs text-ash-500">
                        GPS accuracy: {Math.round(reading.accuracy)} m{' '}
                        {eligible
                            ? ' / Location eligible'
                            : ' / A fresh reading within 100 m is required'}
                    </p>
                )}
                {selectedRoute.status === 'in_progress' &&
                    current?.status === 'pending' && (
                        <>
                            <div className="grid grid-cols-2 gap-2">
                                <Button
                                    variant="outline"
                                    onClick={locate}
                                    disabled={locating}
                                >
                                    <LocateFixed className="size-4" />
                                    {locating ? 'Locating...' : 'Check GPS'}
                                </Button>
                                <Button
                                    className="bg-brand-blue text-white hover:bg-brand-blue-hover dark:hover:bg-brand-blue-hover"
                                    disabled={!eligible}
                                    onClick={() => setDialog('gps')}
                                >
                                    Confirm Arrival
                                </Button>
                            </div>
                            {simulationAllowed && (
                                <Button
                                    variant="outline"
                                    className="w-full border-brand-red text-brand-red"
                                    onClick={() => setDialog('simulation')}
                                >
                                    Simulate Arrival - Test Mode
                                </Button>
                            )}
                        </>
                    )}
                {selectedRoute.status === 'in_progress' &&
                    current?.status === 'arrived' &&
                    current.stock_id && (
                        <Button
                            asChild
                            className="w-full bg-brand-blue text-white hover:bg-brand-blue-hover"
                        >
                            <Link
                                onClick={(event) => {
                                    if (
                                        event.button !== 0 ||
                                        event.metaKey ||
                                        event.ctrlKey ||
                                        event.shiftKey ||
                                        event.altKey
                                    )
                                        return;
                                    try {
                                        rememberWorkerHandover(sessionStorage, {
                                            driver,
                                            assignment: selectedRoute.assign_id,
                                            stop: current.stop_id,
                                            stock: current.stock_id!,
                                        });
                                    } catch {
                                        /* Normal navigation remains available. */
                                    }
                                }}
                                href={
                                    '/driver/stock-route?' +
                                    new URLSearchParams({
                                        week: filters.week,
                                        week_start: filters.week_start,
                                        assignment: selectedRoute.assign_id,
                                        stock: current.stock_id ?? '',
                                    })
                                }
                            >
                                Open Worker Handover
                            </Link>
                        </Button>
                    )}
                {Object.values(form.errors).map((error) => (
                    <p
                        key={error}
                        role="alert"
                        className="text-sm text-brand-red"
                    >
                        {error}
                    </p>
                ))}
            </section>
            <Dialog
                open={finishOpen}
                onOpenChange={(open) => {
                    if (!finishing.current) setFinishOpen(open);
                }}
            >
                <DialogContent
                    className="application-shell rounded-2xl border-ash-200 bg-white text-brand-blue"
                    overlayClassName="bg-brand-blue/45 backdrop-blur-sm"
                >
                    <DialogHeader>
                        <DialogTitle>Finish Journey</DialogTitle>
                        <DialogDescription>
                            All delivery stops are complete. Finish this
                            journey?
                        </DialogDescription>
                    </DialogHeader>
                    <div className="flex flex-wrap justify-end gap-3">
                        <Button
                            variant="destructive"
                            className="bg-brand-red text-white hover:bg-brand-red-hover dark:hover:bg-brand-red-hover"
                            disabled={finishForm.processing}
                            onClick={() => setFinishOpen(false)}
                        >
                            Cancel
                        </Button>
                        <Button
                            className="bg-emerald-700 text-white hover:bg-emerald-800 dark:hover:bg-emerald-800"
                            disabled={
                                finishForm.processing ||
                                selectedRoute.status !== 'in_progress' ||
                                !allStopsCompleted
                            }
                            onClick={() => {
                                if (
                                    finishing.current ||
                                    !allStopsCompleted ||
                                    selectedRoute.status !== 'in_progress'
                                )
                                    return;
                                finishing.current = true;
                                finishForm.post(
                                    '/driver/routes/' +
                                        selectedRoute.assign_id +
                                        '/finish?' +
                                        query,
                                    {
                                        onSuccess: () => setFinishOpen(false),
                                        onError: () => setFinishOpen(false),
                                        onFinish: () => {
                                            finishing.current = false;
                                        },
                                    },
                                );
                            }}
                        >
                            Confirm Finish
                        </Button>
                    </div>
                </DialogContent>
            </Dialog>
            <Dialog
                open={dialog !== null}
                onOpenChange={(open) => {
                    if (!open && !form.processing) setDialog(null);
                }}
            >
                <DialogContent
                    className="application-shell rounded-2xl border-ash-200 bg-white text-brand-blue"
                    overlayClassName="bg-brand-blue/45 backdrop-blur-sm"
                >
                    <DialogHeader>
                        <DialogTitle>
                            {dialog === 'simulation'
                                ? 'Simulate Arrival - Test Mode'
                                : `Arrived at Stop ${current?.stop_sequence} - ${current?.worker_name}`}
                        </DialogTitle>
                        <DialogDescription>
                            {dialog === 'simulation'
                                ? 'This records an explicitly simulated local test arrival. It does not claim your device is at the Worker location or create GPS telemetry.'
                                : 'You are at the selected delivery location. Confirm arrival to continue with the NET handover.'}
                        </DialogDescription>
                    </DialogHeader>
                    <div className="flex flex-wrap justify-end gap-3">
                        <Button
                            variant="destructive"
                            className="bg-brand-red text-white hover:bg-brand-red-hover dark:hover:bg-brand-red-hover"
                            disabled={form.processing}
                            onClick={() => setDialog(null)}
                        >
                            Cancel
                        </Button>
                        <Button
                            className="bg-brand-blue text-white hover:bg-brand-blue-hover dark:hover:bg-brand-blue-hover"
                            disabled={
                                form.processing ||
                                (dialog === 'gps' && !eligible)
                            }
                            onClick={() => {
                                if (!current || form.processing) return;
                                form.transform((data) => ({
                                    ...data,
                                    ...(dialog === 'gps' ? reading : {}),
                                }));
                                if (current.stock_id) {
                                    try {
                                        rememberWorkerHandover(sessionStorage, {
                                            driver,
                                            assignment: selectedRoute.assign_id,
                                            stop: current.stop_id,
                                            stock: current.stock_id,
                                        });
                                    } catch {
                                        /* Normal navigation remains available. */
                                    }
                                }
                                form.post(
                                    `/driver/routes/${selectedRoute.assign_id}/stops/${current.stop_id}/${dialog === 'simulation' ? 'simulate-arrival' : 'arrival'}?` +
                                        query,
                                    {
                                        onError: () => {
                                            try {
                                                clearWorkerHandover(
                                                    sessionStorage,
                                                );
                                            } catch {
                                                /* Optional storage. */
                                            }
                                        },
                                        onCancel: () => {
                                            try {
                                                clearWorkerHandover(
                                                    sessionStorage,
                                                );
                                            } catch {
                                                /* Optional storage. */
                                            }
                                        },
                                    },
                                );
                            }}
                        >
                            Confirm Arrival
                        </Button>
                    </div>
                </DialogContent>
            </Dialog>
        </div>
    );
}
