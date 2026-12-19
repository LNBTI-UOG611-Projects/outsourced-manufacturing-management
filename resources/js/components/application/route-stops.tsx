import { Head, Link, router } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { index as managerIndex } from '@/routes/manager/routes';
import {
    index as supervisorIndex,
    updateStops,
} from '@/routes/supervisor/routes';

type Worker = {
    user_id: string;
    name: string;
    address: string;
    latitude: string | number | null;
    longitude: string | number | null;
    eligible?: boolean;
    stop_sequence?: number | null;
};

export type RouteStopsProps = {
    route: {
        route_id: string;
        route_name: string;
        zone_name: string;
        status: string;
        version: string;
    };
    stops: Worker[];
    workers: Worker[];
    readOnlyReason: string | null;
};

function hasLocation(worker: Worker) {
    return worker.latitude !== null && worker.longitude !== null;
}

export default function RouteStops({
    route,
    stops,
    workers,
    readOnlyReason,
    supervisor,
}: RouteStopsProps & { supervisor: boolean }) {
    const [draft, setDraft] = useState(stops);
    const [selected, setSelected] = useState('');
    const [saving, setSaving] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const editable = readOnlyReason === null && supervisor;
    const original = stops.map((worker) => worker.user_id);
    const order = draft.map((worker) => worker.user_id);
    const dirty =
        editable && JSON.stringify(original) !== JSON.stringify(order);
    const candidates = [
        ...workers,
        ...stops.filter((worker) => worker.eligible),
    ].filter((worker) => !order.includes(worker.user_id));
    const selectedWorker = candidates.find(
        (worker) => worker.user_id === selected,
    );
    const back = supervisor ? supervisorIndex() : managerIndex();

    useEffect(() => {
        if (!dirty) return;
        const warn = (event: BeforeUnloadEvent) => {
            event.preventDefault();
            event.returnValue = '';
        };
        window.addEventListener('beforeunload', warn);
        const stopListening = router.on('before', (event) => {
            if (event.detail.visit.method === 'get') {
                return window.confirm('Discard unsaved stop changes?');
            }
        });
        return () => {
            window.removeEventListener('beforeunload', warn);
            stopListening();
        };
    }, [dirty]);

    function move(index: number, offset: number) {
        const next = [...draft];
        const target = index + offset;
        [next[index], next[target]] = [next[target], next[index]];
        setDraft(next);
    }

    function save() {
        router.put(
            updateStops(route.route_id).url,
            { version: route.version, workers: order },
            {
                preserveScroll: true,
                onStart: () => {
                    setSaving(true);
                    setErrors({});
                },
                onError: setErrors,
                onSuccess: () => setSelected(''),
                onFinish: () => setSaving(false),
            },
        );
    }

    return (
        <div className="mx-auto grid max-w-5xl gap-6 text-soft-black">
            <Head title={`Stops · ${route.route_name}`} />
            <div className="flex flex-wrap items-start justify-between gap-4">
                <div className="grid gap-1">
                    <h1 className="text-2xl font-bold break-words text-brand-blue sm:text-3xl">
                        {route.route_name}
                    </h1>
                    <p className="text-sm text-ash-500">
                        {route.zone_name} ·{' '}
                        <span className="capitalize">{route.status}</span>
                    </p>
                </div>
                <Button variant="outline" asChild>
                    <Link href={back}>Back to routes</Link>
                </Button>
            </div>
            {readOnlyReason && (
                <p className="rounded-lg bg-brand-blue-light p-4 text-sm text-brand-blue">
                    {readOnlyReason}
                </p>
            )}
            <section
                aria-label="Stop list status"
                className="grid gap-2 rounded-lg border border-ash-200 bg-white p-4"
            >
                <h2 className="font-semibold text-brand-blue">
                    Visiting order
                </h2>
                <p role="status" className="text-sm text-ash-500">
                    {draft.length} {draft.length === 1 ? 'stop' : 'stops'} ·{' '}
                    {dirty ? 'Unsaved draft changes' : 'Saved list'}
                </p>
                {!draft.length ? (
                    <p className="text-sm text-brand-red">
                        Not ready: add at least one stop.
                    </p>
                ) : draft.some((worker) => !hasLocation(worker)) ? (
                    <p className="text-sm text-brand-red">
                        Not ready: one or more stops have missing coordinates.
                    </p>
                ) : (
                    <p className="text-sm text-ash-500">
                        All stops have coordinates. Operational eligibility and
                        optimization still need review.
                    </p>
                )}
            </section>
            {editable && (
                <div className="flex flex-wrap items-end gap-3 rounded-lg border border-ash-200 bg-white p-4">
                    <div className="grid min-w-0 gap-2">
                        <Label htmlFor="stop-worker">
                            Eligible Outside Worker
                        </Label>
                        <select
                            id="stop-worker"
                            value={selected}
                            onChange={(event) =>
                                setSelected(event.target.value)
                            }
                            disabled={saving}
                            className="h-9 max-w-full rounded-md border border-ash-300 bg-white px-3 text-sm"
                        >
                            <option value="">
                                {candidates.length
                                    ? 'Select a worker'
                                    : 'No additional workers available'}
                            </option>
                            {candidates.map((worker) => (
                                <option
                                    value={worker.user_id}
                                    key={worker.user_id}
                                >
                                    {worker.name}
                                </option>
                            ))}
                        </select>
                    </div>
                    <Button
                        type="button"
                        disabled={!selectedWorker || saving}
                        onClick={() => {
                            if (selectedWorker)
                                setDraft([...draft, selectedWorker]);
                            setSelected('');
                        }}
                    >
                        Add stop
                    </Button>
                </div>
            )}
            <ol className="divide-y divide-ash-200 rounded-lg border border-ash-200 bg-white">
                {draft.map((worker, index) => (
                    <li
                        key={worker.user_id}
                        className="flex flex-wrap items-start justify-between gap-4 p-4"
                    >
                        <div className="min-w-0">
                            <h3 className="font-semibold break-words text-brand-blue">
                                {editable
                                    ? index + 1
                                    : (worker.stop_sequence ?? 'Unordered')}
                                . {worker.name}
                            </h3>
                            <p className="text-sm break-words text-ash-500">
                                {worker.address}
                            </p>
                            {hasLocation(worker) ? (
                                <p className="text-sm text-ash-500">
                                    Location available · Latitude{' '}
                                    {worker.latitude}, longitude{' '}
                                    {worker.longitude}
                                </p>
                            ) : (
                                <p className="text-sm font-medium text-brand-red">
                                    Missing coordinates
                                </p>
                            )}
                            {worker.eligible === false && (
                                <p className="text-sm text-brand-red">
                                    Worker no longer meets the current zone or
                                    account eligibility rules.
                                </p>
                            )}
                        </div>
                        {editable && (
                            <div className="flex flex-wrap gap-2">
                                <Button
                                    variant="outline"
                                    size="sm"
                                    aria-label={`Move ${worker.name} up`}
                                    disabled={index === 0 || saving}
                                    onClick={() => move(index, -1)}
                                >
                                    Up
                                </Button>
                                <Button
                                    variant="outline"
                                    size="sm"
                                    aria-label={`Move ${worker.name} down`}
                                    disabled={
                                        index === draft.length - 1 || saving
                                    }
                                    onClick={() => move(index, 1)}
                                >
                                    Down
                                </Button>
                                <Button
                                    variant="outline"
                                    size="sm"
                                    className="text-brand-red"
                                    aria-label={`Remove ${worker.name}`}
                                    disabled={saving}
                                    onClick={() =>
                                        setDraft(
                                            draft.filter(
                                                (item) =>
                                                    item.user_id !==
                                                    worker.user_id,
                                            ),
                                        )
                                    }
                                >
                                    Remove
                                </Button>
                            </div>
                        )}
                    </li>
                ))}
                {!draft.length && (
                    <li className="p-4 text-sm text-ash-500">
                        This route has no stops.
                    </li>
                )}
            </ol>
            {editable && (
                <div className="grid justify-items-end gap-3">
                    <div role="alert">
                        {Object.entries(errors).map(([field, message]) => (
                            <InputError key={field} message={message} />
                        ))}
                    </div>
                    <div className="flex gap-2">
                        <Button
                            variant="outline"
                            disabled={saving}
                            onClick={() => {
                                setDraft(stops);
                                setSelected('');
                                setErrors({});
                            }}
                        >
                            Cancel
                        </Button>
                        <Button disabled={saving} onClick={save}>
                            {saving ? 'Saving…' : 'Save stops'}
                        </Button>
                    </div>
                </div>
            )}
        </div>
    );
}
