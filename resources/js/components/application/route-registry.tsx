import { Form, Head, Link } from '@inertiajs/react';
import { Plus, Search } from 'lucide-react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    index as managerIndex,
    stops as managerStops,
} from '@/routes/manager/routes';
import {
    index as supervisorIndex,
    stops as supervisorStops,
    store,
    update,
} from '@/routes/supervisor/routes';

type Status = 'proposed' | 'approved' | 'cancelled';
type Zone = { zone_id: string; zone_name: string };
type RouteRow = Zone & {
    route_id: string;
    has_journey: boolean;
    route_name: string;
    status: Status;
    version?: string;
};

export type RouteRegistryProps = {
    routes: {
        data: RouteRow[];
        total: number;
        current_page: number;
        last_page: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    zones: Zone[];
    filters: { search: string; status: string; zone_id: string };
};

const primary =
    'bg-brand-blue text-white hover:bg-brand-blue-hover dark:hover:bg-brand-blue-hover';
const outline =
    'border-ash-300 bg-white text-brand-blue hover:bg-brand-blue-light hover:text-brand-blue';
const select =
    'h-9 min-w-0 max-w-full rounded-md border border-ash-300 bg-white px-3 text-sm text-soft-black focus-visible:outline-2 focus-visible:outline-brand-blue';
const statuses = {
    proposed: 'Proposed',
    approved: 'Approved',
    cancelled: 'Cancelled',
};
const badges = {
    proposed: 'bg-brand-blue-light text-brand-blue',
    approved: 'bg-emerald-50 text-emerald-800',
    cancelled: 'bg-brand-red-light text-brand-red',
};

function ZoneOptions({ zones }: { zones: Zone[] }) {
    return zones.map((zone) => (
        <option key={zone.zone_id} value={zone.zone_id}>
            {zone.zone_name}
        </option>
    ));
}

function RouteDialog({
    route,
    zones,
    close,
}: {
    route: RouteRow | null;
    zones: Zone[];
    close: () => void;
}) {
    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open) close();
            }}
        >
            <DialogContent className="application-shell max-h-[90dvh] overflow-y-auto border-ash-200 bg-white text-soft-black sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle className="text-brand-blue">
                        {route ? 'Rename route' : 'Create route'}
                    </DialogTitle>
                    <DialogDescription>
                        {route
                            ? `Zone: ${route.zone_name}. The zone is fixed after creation.`
                            : 'Create a proposed route for one of your assigned zones.'}
                    </DialogDescription>
                </DialogHeader>
                <Form
                    action={route ? update(route.route_id) : store()}
                    onSuccess={close}
                    className="grid gap-4"
                >
                    {({ processing, errors }) => (
                        <>
                            {route ? (
                                <input
                                    type="hidden"
                                    name="version"
                                    value={route.version}
                                />
                            ) : (
                                <div className="grid gap-2">
                                    <Label htmlFor="route-zone">Zone</Label>
                                    <select
                                        id="route-zone"
                                        name="zone_id"
                                        className={select}
                                        defaultValue=""
                                        required
                                        aria-invalid={!!errors.zone_id}
                                    >
                                        <option value="" disabled>
                                            Select a zone
                                        </option>
                                        <ZoneOptions zones={zones} />
                                    </select>
                                    <InputError message={errors.zone_id} />
                                </div>
                            )}
                            <div className="grid gap-2">
                                <Label htmlFor="route-name">Route name</Label>
                                <Input
                                    id="route-name"
                                    name="route_name"
                                    defaultValue={route?.route_name}
                                    maxLength={180}
                                    required
                                    autoComplete="off"
                                    aria-invalid={!!errors.route_name}
                                />
                                <InputError
                                    message={
                                        errors.route_name ?? errors.version
                                    }
                                />
                            </div>
                            <DialogFooter>
                                <Button
                                    type="button"
                                    variant="outline"
                                    className={outline}
                                    disabled={processing}
                                    onClick={close}
                                >
                                    Cancel
                                </Button>
                                <Button
                                    className={primary}
                                    disabled={processing}
                                >
                                    {route ? 'Save changes' : 'Create route'}
                                </Button>
                            </DialogFooter>
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}

export default function RouteRegistry({
    routes,
    zones,
    filters,
    supervisor,
}: RouteRegistryProps & { supervisor: boolean }) {
    const [dialog, setDialog] = useState<RouteRow | 'create' | null>(null);
    const index = supervisor ? supervisorIndex : managerIndex;

    return (
        <div className="mx-auto grid max-w-5xl gap-6 text-soft-black">
            <Head title="Route Registry" />
            <div className="flex flex-wrap items-start justify-between gap-4">
                <h1 className="text-2xl font-bold tracking-tight text-brand-blue sm:text-3xl">
                    Route Registry
                </h1>
                {supervisor && zones.length > 0 && (
                    <Button
                        className={primary}
                        onClick={() => setDialog('create')}
                    >
                        <Plus aria-hidden="true" />
                        Create route
                    </Button>
                )}
            </div>
            <Form
                action={index()}
                key={JSON.stringify(filters)}
                className="flex flex-wrap items-end gap-3 rounded-lg border border-ash-200 bg-white p-4"
            >
                <div className="grid w-full max-w-sm gap-2">
                    <Label htmlFor="route-search">Search route or zone</Label>
                    <Input
                        id="route-search"
                        name="search"
                        maxLength={180}
                        defaultValue={filters.search}
                    />
                </div>
                <div className="grid max-w-full gap-2">
                    <Label htmlFor="zone-filter">Zone</Label>
                    <select
                        id="zone-filter"
                        name="zone_id"
                        className={select}
                        defaultValue={filters.zone_id}
                    >
                        <option value="">All zones</option>
                        <ZoneOptions zones={zones} />
                    </select>
                </div>
                <div className="grid gap-2">
                    <Label htmlFor="route-status">Status</Label>
                    <select
                        id="route-status"
                        name="status"
                        className={select}
                        defaultValue={filters.status}
                    >
                        <option value="">All statuses</option>
                        {Object.entries(statuses).map(([status, label]) => (
                            <option key={status} value={status}>
                                {label}
                            </option>
                        ))}
                    </select>
                </div>
                <Button className={primary}>
                    <Search aria-hidden="true" />
                    Apply filters
                </Button>
                <Button variant="outline" className={outline} asChild>
                    <Link href={index()}>Clear filters</Link>
                </Button>
            </Form>
            <div className="overflow-x-auto rounded-lg border border-ash-200 bg-white">
                <table className="w-full min-w-[500px] text-center text-sm">
                    <caption className="sr-only">Route registry</caption>
                    <thead className="bg-brand-blue text-white">
                        <tr>
                            <th scope="col" className="px-4 py-3 text-left">
                                Route
                            </th>
                            <th scope="col" className="px-4 py-3">
                                Zone
                            </th>
                            <th scope="col" className="px-4 py-3">
                                Status
                            </th>
                            <th scope="col" className="px-4 py-3">
                                Actions
                            </th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-ash-200">
                        {routes.data.map((route) => (
                            <tr key={route.route_id}>
                                <th
                                    scope="row"
                                    className="px-4 py-3 text-left font-medium break-all"
                                >
                                    {route.route_name}
                                </th>
                                <td className="px-4 py-3 break-words">
                                    {route.zone_name}
                                </td>
                                <td className="px-4 py-3">
                                    <span
                                        className={`rounded-md px-2 py-1 font-medium ${badges[route.status]}`}
                                    >
                                        {statuses[route.status]}
                                    </span>
                                </td>
                                <td className="px-4 py-3">
                                    <div className="flex flex-wrap justify-center gap-2">
                                        <Button
                                            variant="outline"
                                            className={outline}
                                            size="sm"
                                            asChild
                                        >
                                            <Link
                                                href={(supervisor
                                                    ? supervisorStops
                                                    : managerStops)(
                                                    route.route_id,
                                                )}
                                            >
                                                {supervisor &&
                                                route.status === 'proposed' &&
                                                !route.has_journey
                                                    ? 'Manage stops'
                                                    : 'View stops'}
                                            </Link>
                                        </Button>
                                        {supervisor &&
                                            route.status === 'proposed' && (
                                                <Button
                                                    variant="outline"
                                                    className={outline}
                                                    size="sm"
                                                    aria-label={`Rename ${route.route_name}`}
                                                    onClick={() =>
                                                        setDialog(route)
                                                    }
                                                >
                                                    Rename
                                                </Button>
                                            )}
                                    </div>
                                </td>
                            </tr>
                        ))}
                        {!routes.data.length && (
                            <tr>
                                <td
                                    colSpan={4}
                                    className="px-4 py-10 text-ash-500"
                                >
                                    {supervisor && !zones.length
                                        ? 'You have no currently assigned zones.'
                                        : 'No routes match these filters.'}
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>
            <nav
                aria-label="Route registry pages"
                className="flex flex-wrap items-center justify-between gap-3 text-sm"
            >
                <p>
                    {routes.total} {routes.total === 1 ? 'route' : 'routes'} ·
                    Page {routes.current_page} of {routes.last_page}
                </p>
                <div className="flex gap-2">
                    {routes.prev_page_url ? (
                        <Button variant="outline" className={outline} asChild>
                            <Link href={routes.prev_page_url} preserveScroll>
                                Previous
                            </Link>
                        </Button>
                    ) : (
                        <Button variant="outline" className={outline} disabled>
                            Previous
                        </Button>
                    )}
                    {routes.next_page_url ? (
                        <Button variant="outline" className={outline} asChild>
                            <Link href={routes.next_page_url} preserveScroll>
                                Next
                            </Link>
                        </Button>
                    ) : (
                        <Button variant="outline" className={outline} disabled>
                            Next
                        </Button>
                    )}
                </div>
            </nav>
            {supervisor && dialog && (
                <RouteDialog
                    route={dialog === 'create' ? null : dialog}
                    zones={zones}
                    close={() => setDialog(null)}
                />
            )}
        </div>
    );
}
