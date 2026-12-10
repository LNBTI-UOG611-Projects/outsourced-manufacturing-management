import { Form, Head, Link, router } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { index as managerIndex } from '@/routes/manager/journeys';
import {
    cancel,
    index as supervisorIndex,
    options,
    store,
    update,
} from '@/routes/supervisor/journeys';

type Zone = { zone_id: string; zone_name: string };
type RouteChoice = {
    route_id: string;
    route_name: string;
    zone_name: string;
    delivery_day: number;
};
type Journey = RouteChoice & {
    assign_id: string;
    delivery_staff_id: string;
    schedule_date: string;
    status: string;
    driver_name: string;
    vehicle_number: string;
    stop_count: number;
    version?: string;
};
type Driver = {
    id: string;
    name: string;
    number: string | null;
    vehicleStatus: string | null;
    availability: string;
    reason: string | null;
};
export type JourneyProps = {
    journeys: {
        data: Journey[];
        total: number;
        current_page: number;
        last_page: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    routes: RouteChoice[];
    zones: Zone[];
    filters: { search: string; zone_id: string; date: string; status: string };
    today: string;
};

const statuses = {
    scheduled: 'Scheduled',
    in_progress: 'In progress',
    completed: 'Completed',
    cancelled: 'Cancelled',
};
const days = [
    'Monday',
    'Tuesday',
    'Wednesday',
    'Thursday',
    'Friday',
    'Saturday',
    'Sunday',
];
const select =
    'h-9 min-w-0 max-w-full rounded-md border border-ash-300 bg-white px-3 text-sm text-soft-black focus-visible:outline-2 focus-visible:outline-brand-blue';
const primary = 'bg-brand-blue text-white hover:bg-brand-blue-hover';
const secondary =
    'border-ash-300 bg-white text-brand-blue hover:bg-brand-blue-light hover:text-brand-blue';

function AllocationForm({
    journey,
    routes,
    today,
    close,
}: {
    journey: Journey | null;
    routes: RouteChoice[];
    today: string;
    close: () => void;
}) {
    const [routeId, setRouteId] = useState(journey?.route_id ?? '');
    const [date, setDate] = useState(journey?.schedule_date ?? '');
    const [driverId, setDriverId] = useState(journey?.delivery_staff_id ?? '');
    const [result, setResult] = useState<{
        key: string;
        drivers: Driver[];
        error: string;
    } | null>(null);
    const route = journey ?? routes.find((item) => item.route_id === routeId);
    const key = routeId && date ? `${routeId}:${date}` : '';
    const current = result?.key === key ? result : null;
    const driver = current?.drivers.find((item) => item.id === driverId);
    const assignment = journey?.assign_id;

    useEffect(() => {
        if (!key) return;
        const controller = new AbortController();
        void (async () => {
            try {
                const url = options.url({
                    query: { route_id: routeId, date, assignment },
                });
                const response = await fetch(url, {
                    headers: { Accept: 'application/json' },
                    signal: controller.signal,
                });
                const payload = await response.json();
                if (!controller.signal.aborted) {
                    setResult(
                        response.ok
                            ? { key, drivers: payload as Driver[], error: '' }
                            : {
                                  key,
                                  drivers: [],
                                  error:
                                      payload.message ??
                                      'Driver choices are unavailable.',
                              },
                    );
                }
            } catch {
                if (!controller.signal.aborted)
                    setResult({
                        key,
                        drivers: [],
                        error: 'Driver choices could not be loaded. Change the date or reopen this dialog to retry.',
                    });
            }
        })();
        return () => controller.abort();
    }, [assignment, date, key, routeId]);

    return (
        <Form
            action={journey ? update(journey.assign_id) : store()}
            onSuccess={close}
            className="grid gap-4"
        >
            {({ errors, processing }) => (
                <>
                    {journey ? (
                        <>
                            <p className="text-sm font-medium">
                                {journey.route_name} · {journey.zone_name}
                            </p>
                            <input
                                type="hidden"
                                name="version"
                                value={journey.version}
                            />
                        </>
                    ) : (
                        <div className="grid gap-2">
                            <Label htmlFor="journey-route">
                                Approved route
                            </Label>
                            <select
                                id="journey-route"
                                name="route_id"
                                className={select}
                                value={routeId}
                                required
                                onChange={(e) => {
                                    setRouteId(e.target.value);
                                    setDriverId('');
                                    setResult(null);
                                }}
                            >
                                <option value="">Select a route</option>
                                {routes.map((item) => (
                                    <option
                                        key={item.route_id}
                                        value={item.route_id}
                                    >
                                        {item.route_name} · {item.zone_name}
                                    </option>
                                ))}
                            </select>
                        </div>
                    )}
                    {route && (
                        <p className="text-sm text-brand-blue">
                            Delivery day: {days[route.delivery_day - 1]}
                        </p>
                    )}
                    <div className="grid gap-2">
                        <Label htmlFor="schedule-date">Scheduled date</Label>
                        <Input
                            id="schedule-date"
                            name="schedule_date"
                            type="date"
                            min={today}
                            required
                            value={date}
                            onChange={(e) => {
                                setDate(e.target.value);
                                setDriverId('');
                                setResult(null);
                            }}
                        />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="journey-driver">Driver</Label>
                        <select
                            id="journey-driver"
                            name="driver_id"
                            className={select}
                            value={driverId}
                            required
                            disabled={!current?.drivers.length}
                            onChange={(e) => setDriverId(e.target.value)}
                        >
                            <option value="">Select a Driver</option>
                            {current?.drivers.map((item) => (
                                <option key={item.id} value={item.id}>
                                    {item.name}
                                    {item.reason ? ` · ${item.reason}` : ''}
                                </option>
                            ))}
                        </select>
                        {!key && (
                            <p className="text-sm text-ash-500">
                                Choose a route and date to check availability.
                            </p>
                        )}
                        {key && !current && (
                            <p role="status" className="text-sm text-ash-500">
                                Checking Driver and vehicle availability…
                            </p>
                        )}
                        <InputError message={current?.error} />
                        {current &&
                            !current.error &&
                            !current.drivers.some(
                                (item) => item.reason === null,
                            ) && (
                                <p className="text-sm text-brand-red">
                                    No eligible Drivers for this route and date.
                                </p>
                            )}
                    </div>
                    {driver && (
                        <div className="grid gap-1 rounded-md bg-brand-blue-light p-3 text-sm">
                            <p>
                                Driver availability:{' '}
                                <strong>{driver.availability}</strong>
                            </p>
                            <p>
                                Owned vehicle:{' '}
                                <strong>{driver.number ?? 'None'}</strong>
                            </p>
                            <p>
                                Stored vehicle availability:{' '}
                                <strong>
                                    {driver.vehicleStatus ?? 'No vehicle'}
                                </strong>
                            </p>
                            <InputError message={driver.reason ?? undefined} />
                        </div>
                    )}
                    <div role="alert">
                        {Object.entries(errors).map(([field, value]) => (
                            <InputError key={field} message={value} />
                        ))}
                    </div>
                    <div className="flex justify-end gap-2">
                        <Button
                            type="button"
                            variant="outline"
                            className={secondary}
                            onClick={close}
                        >
                            Close
                        </Button>
                        <Button
                            className={primary}
                            disabled={
                                processing || !driver || driver.reason !== null
                            }
                        >
                            {journey ? 'Save changes' : 'Confirm assignment'}
                        </Button>
                    </div>
                </>
            )}
        </Form>
    );
}

type ActiveDialog =
    | { mode: 'view' | 'edit' | 'cancel'; journey: Journey }
    | { mode: 'create'; journey: null };

export default function JourneyRegistry({
    journeys,
    routes,
    zones,
    filters,
    today,
    supervisor,
}: JourneyProps & { supervisor: boolean }) {
    const [dialog, setDialog] = useState<ActiveDialog | null>(null);
    const [confirmed, setConfirmed] = useState(false);
    const index = supervisor ? supervisorIndex : managerIndex;
    function close() {
        setDialog(null);
        setConfirmed(false);
    }
    return (
        <div className="mx-auto grid max-w-6xl min-w-0 gap-6 text-soft-black">
            <Head title="Journey Assignments" />
            <div className="flex flex-wrap items-center justify-between gap-3">
                <h1 className="text-2xl font-bold text-brand-blue sm:text-3xl">
                    Journey Assignments
                </h1>
                {supervisor && (
                    <Button
                        className={primary}
                        disabled={!routes.length}
                        onClick={() =>
                            setDialog({ mode: 'create', journey: null })
                        }
                    >
                        Assign journey
                    </Button>
                )}
            </div>
            {supervisor && !routes.length && (
                <p className="text-sm text-ash-500">
                    No approved routes with an eligible, fully located stop list
                    are available in your zones.
                </p>
            )}
            <Form
                action={index()}
                key={JSON.stringify(filters)}
                className="flex flex-wrap items-end gap-3 rounded-lg border border-ash-200 bg-white p-4"
            >
                <div className="grid gap-2">
                    <Label htmlFor="journey-search">Search</Label>
                    <Input
                        id="journey-search"
                        name="search"
                        defaultValue={filters.search}
                        maxLength={180}
                        placeholder="Route, zone, Driver or vehicle"
                    />
                </div>
                <div className="grid gap-2">
                    <Label htmlFor="journey-zone">Zone</Label>
                    <select
                        className={select}
                        id="journey-zone"
                        name="zone_id"
                        defaultValue={filters.zone_id}
                    >
                        <option value="">All zones</option>
                        {zones.map((zone) => (
                            <option key={zone.zone_id} value={zone.zone_id}>
                                {zone.zone_name}
                            </option>
                        ))}
                    </select>
                </div>
                <div className="grid gap-2">
                    <Label htmlFor="journey-date-filter">Date</Label>
                    <Input
                        id="journey-date-filter"
                        type="date"
                        name="date"
                        defaultValue={filters.date}
                    />
                </div>
                <div className="grid gap-2">
                    <Label htmlFor="journey-status">Status</Label>
                    <select
                        className={select}
                        id="journey-status"
                        name="status"
                        defaultValue={filters.status}
                    >
                        <option value="">All statuses</option>
                        {Object.entries(statuses).map(([value, label]) => (
                            <option key={value} value={value}>
                                {label}
                            </option>
                        ))}
                    </select>
                </div>
                <Button className={primary}>Apply filters</Button>
                <Button variant="outline" className={secondary} asChild>
                    <Link href={index()}>Clear filters</Link>
                </Button>
            </Form>
            <div className="overflow-x-auto rounded-lg border border-ash-200 bg-white">
                <table className="w-full min-w-[690px] text-left text-sm">
                    <thead className="bg-brand-blue text-white">
                        <tr>
                            {[
                                'Route and zone',
                                'Date',
                                'Driver and vehicle',
                                'Stops',
                                'Status',
                                'Actions',
                            ].map((label) => (
                                <th
                                    className="px-4 py-3"
                                    scope="col"
                                    key={label}
                                >
                                    {label}
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-ash-200">
                        {journeys.data.map((journey) => (
                            <tr key={journey.assign_id}>
                                <th scope="row" className="px-4 py-3">
                                    {journey.route_name}
                                    <span className="block font-normal text-ash-500">
                                        {journey.zone_name}
                                    </span>
                                </th>
                                <td className="px-4 py-3">
                                    {journey.schedule_date}
                                </td>
                                <td className="px-4 py-3">
                                    {journey.driver_name}
                                    <span className="block text-ash-500">
                                        {journey.vehicle_number}
                                    </span>
                                </td>
                                <td className="px-4 py-3">
                                    {journey.stop_count}
                                </td>
                                <td className="px-4 py-3">
                                    <span className="rounded bg-brand-blue-light px-2 py-1 text-brand-blue">
                                        {
                                            statuses[
                                                journey.status as keyof typeof statuses
                                            ]
                                        }
                                    </span>
                                </td>
                                <td className="px-4 py-3">
                                    <div className="flex flex-wrap gap-2">
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            onClick={() =>
                                                setDialog({
                                                    mode: 'view',
                                                    journey,
                                                })
                                            }
                                        >
                                            View
                                        </Button>
                                        {supervisor &&
                                            journey.status === 'scheduled' && (
                                                <>
                                                    <Button
                                                        variant="outline"
                                                        size="sm"
                                                        onClick={() =>
                                                            setDialog({
                                                                mode: 'edit',
                                                                journey,
                                                            })
                                                        }
                                                    >
                                                        Edit
                                                    </Button>
                                                    <Button
                                                        variant="outline"
                                                        size="sm"
                                                        className="text-brand-red"
                                                        onClick={() =>
                                                            setDialog({
                                                                mode: 'cancel',
                                                                journey,
                                                            })
                                                        }
                                                    >
                                                        Cancel journey
                                                    </Button>
                                                </>
                                            )}
                                    </div>
                                </td>
                            </tr>
                        ))}
                        {!journeys.data.length && (
                            <tr>
                                <td
                                    colSpan={6}
                                    className="px-4 py-10 text-center text-ash-500"
                                >
                                    No journeys match these filters.
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>
            <nav
                aria-label="Journey pages"
                className="flex flex-wrap items-center justify-between gap-2 text-sm"
            >
                <p>
                    {journeys.total} journeys · Page {journeys.current_page} of{' '}
                    {journeys.last_page}
                </p>
                <div className="flex gap-2">
                    {(
                        [
                            ['Previous', journeys.prev_page_url],
                            ['Next', journeys.next_page_url],
                        ] as const
                    ).map(([label, url]) =>
                        url ? (
                            <Button key={label} variant="outline" asChild>
                                <Link href={url} preserveScroll>
                                    {label}
                                </Link>
                            </Button>
                        ) : (
                            <Button key={label} variant="outline" disabled>
                                {label}
                            </Button>
                        ),
                    )}
                </div>
            </nav>
            {dialog && (
                <Dialog
                    open
                    onOpenChange={(open) => {
                        if (!open) close();
                    }}
                >
                    <DialogContent className="application-shell max-h-[90dvh] overflow-y-auto border-ash-200 bg-white text-soft-black">
                        <DialogHeader>
                            <DialogTitle className="text-brand-blue">
                                {
                                    {
                                        create: 'Assign journey',
                                        edit: 'Edit journey',
                                        view: 'Journey details',
                                        cancel: 'Cancel journey',
                                    }[dialog.mode]
                                }
                            </DialogTitle>
                            <DialogDescription>
                                {dialog.mode === 'cancel'
                                    ? 'Cancellation releases the schedule slot. The historical journey record will remain.'
                                    : 'Review the route, schedule and Driver assignment.'}
                            </DialogDescription>
                        </DialogHeader>
                        {dialog.mode === 'create' || dialog.mode === 'edit' ? (
                            <AllocationForm
                                journey={dialog.journey}
                                routes={routes}
                                today={today}
                                close={close}
                            />
                        ) : dialog.mode === 'view' ? (
                            <dl className="grid grid-cols-2 gap-3 text-sm">
                                {Object.entries({
                                    Route: dialog.journey.route_name,
                                    Zone: dialog.journey.zone_name,
                                    Date: dialog.journey.schedule_date,
                                    Driver: dialog.journey.driver_name,
                                    Vehicle: dialog.journey.vehicle_number,
                                    Stops: dialog.journey.stop_count,
                                    Status: statuses[
                                        dialog.journey
                                            .status as keyof typeof statuses
                                    ],
                                }).map(([label, value]) => (
                                    <div key={label}>
                                        <dt className="font-semibold">
                                            {label}
                                        </dt>
                                        <dd>{value}</dd>
                                    </div>
                                ))}
                            </dl>
                        ) : (
                            <Form
                                action={cancel(dialog.journey.assign_id)}
                                onSuccess={close}
                                className="grid gap-4"
                            >
                                {({ processing, errors }) => (
                                    <>
                                        <p className="text-sm">
                                            {dialog.journey.route_name} ·{' '}
                                            {dialog.journey.schedule_date}
                                        </p>
                                        <input
                                            type="hidden"
                                            name="version"
                                            value={dialog.journey.version}
                                        />
                                        <label className="flex items-center gap-2 text-sm">
                                            <input
                                                name="confirmed"
                                                type="checkbox"
                                                value="1"
                                                checked={confirmed}
                                                onChange={(e) =>
                                                    setConfirmed(
                                                        e.target.checked,
                                                    )
                                                }
                                            />{' '}
                                            Confirm cancellation
                                        </label>
                                        <div role="alert">
                                            {Object.entries(errors).map(
                                                ([field, value]) => (
                                                    <InputError
                                                        key={field}
                                                        message={value}
                                                    />
                                                ),
                                            )}
                                        </div>
                                        {errors.version && (
                                            <Button
                                                type="button"
                                                variant="outline"
                                                onClick={() => {
                                                    close();
                                                    router.reload();
                                                }}
                                            >
                                                Reload registry
                                            </Button>
                                        )}
                                        <Button
                                            className="bg-brand-red text-white hover:bg-brand-red-hover"
                                            disabled={!confirmed || processing}
                                        >
                                            Confirm cancellation
                                        </Button>
                                    </>
                                )}
                            </Form>
                        )}
                    </DialogContent>
                </Dialog>
            )}
        </div>
    );
}
