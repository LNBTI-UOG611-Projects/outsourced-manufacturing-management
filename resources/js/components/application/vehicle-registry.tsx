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
import { index as adminIndex, store, update } from '@/routes/admin/vehicles';
import { index as managerIndex } from '@/routes/manager/vehicles';
import { index as supervisorIndex } from '@/routes/supervisor/vehicles';
import { update as updateAvailability } from '@/routes/supervisor/vehicles/availability';

type Status = 'available' | 'unavailable';
type Vehicle = {
    vehicle_id: string;
    number: string;
    driver_name: string;
    status: Status;
    version: string;
    assignment_impact?: {
        scheduled: number;
        in_progress: number;
        token: string;
    };
};
type Driver = { user_id: string; name: string };

export type RegistryProps = {
    vehicles: {
        data: Vehicle[];
        current_page: number;
        last_page: number;
        total: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    filters: { search: string; status: string };
    drivers: Driver[];
};

const primary =
    'bg-brand-blue text-white hover:bg-brand-blue-hover dark:hover:bg-brand-blue-hover';
const outline =
    'border-ash-300 bg-white text-brand-blue hover:bg-brand-blue-light hover:text-brand-blue';
const select =
    'h-9 rounded-md border border-ash-300 bg-white px-3 text-sm text-soft-black focus-visible:outline-2 focus-visible:outline-brand-blue';

function StatusOptions() {
    return (
        <>
            <option value="available">Available</option>
            <option value="unavailable">Unavailable</option>
        </>
    );
}

function VehicleDialog({
    vehicle,
    drivers,
    close,
    mode,
}: {
    vehicle: Vehicle | null;
    drivers: Driver[];
    close: () => void;
    mode: 'admin' | 'supervisor';
}) {
    const [status, setStatus] = useState<Status>(
        vehicle?.status ?? 'available',
    );
    const [confirmed, setConfirmed] = useState(false);
    const managesAvailability = mode === 'supervisor';
    const availabilityChanged = vehicle !== null && status !== vehicle.status;
    const impact = vehicle?.assignment_impact;
    const warnsAboutAssignments =
        availabilityChanged &&
        status === 'unavailable' &&
        impact &&
        (impact.scheduled > 0 || impact.in_progress > 0);
    const action = vehicle
        ? managesAvailability
            ? updateAvailability(vehicle.vehicle_id)
            : update(vehicle.vehicle_id)
        : store();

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
                        {managesAvailability
                            ? 'Change vehicle availability'
                            : vehicle
                              ? 'Edit registration number'
                              : 'Register vehicle'}
                    </DialogTitle>
                    <DialogDescription>
                        {vehicle
                            ? `Registered to ${vehicle.driver_name}. Vehicle ownership cannot be changed here.`
                            : 'Select an eligible Driver who does not already own a vehicle. New vehicles start as available.'}
                    </DialogDescription>
                </DialogHeader>
                <Form action={action} onSuccess={close} className="grid gap-4">
                    {({ processing, errors }) => (
                        <>
                            {vehicle && (
                                <input
                                    type="hidden"
                                    name="version"
                                    value={vehicle.version}
                                />
                            )}
                            {!managesAvailability && (
                                <div className="grid gap-2">
                                    <Label htmlFor="vehicle-number">
                                        Registration number
                                    </Label>
                                    <Input
                                        id="vehicle-number"
                                        name="number"
                                        required
                                        maxLength={40}
                                        autoComplete="off"
                                        defaultValue={vehicle?.number}
                                        aria-invalid={!!errors.number}
                                    />
                                    <InputError message={errors.number} />
                                </div>
                            )}
                            {!vehicle && (
                                <div className="grid gap-2">
                                    <Label htmlFor="vehicle-driver">
                                        Driver
                                    </Label>
                                    <select
                                        id="vehicle-driver"
                                        name="driver"
                                        className={select}
                                        defaultValue=""
                                        required
                                        aria-invalid={!!errors.driver}
                                    >
                                        <option value="" disabled>
                                            {drivers.length
                                                ? 'Select a Driver'
                                                : 'No eligible Drivers'}
                                        </option>
                                        {drivers.map((driver) => (
                                            <option
                                                key={driver.user_id}
                                                value={driver.user_id}
                                            >
                                                {driver.name}
                                            </option>
                                        ))}
                                    </select>
                                    <InputError message={errors.driver} />
                                </div>
                            )}
                            {managesAvailability && (
                                <div className="grid gap-2">
                                    <Label htmlFor="vehicle-status">
                                        Vehicle availability
                                    </Label>
                                    <select
                                        id="vehicle-status"
                                        name="status"
                                        className={select}
                                        value={status}
                                        aria-invalid={!!errors.status}
                                        onChange={(event) => {
                                            setStatus(
                                                event.target.value as Status,
                                            );
                                            setConfirmed(false);
                                        }}
                                    >
                                        <StatusOptions />
                                    </select>
                                    <InputError message={errors.status} />
                                </div>
                            )}
                            {managesAvailability && impact && (
                                <input
                                    type="hidden"
                                    name="assignment_token"
                                    value={impact.token}
                                />
                            )}
                            {warnsAboutAssignments && (
                                <p
                                    role="alert"
                                    className="rounded-md bg-brand-red-light p-3 text-sm text-brand-red"
                                >
                                    Affected assignments: {impact.scheduled}{' '}
                                    scheduled, {impact.in_progress} in progress.
                                    These assignments will stay as they are.
                                    Resolve them manually.
                                </p>
                            )}
                            {availabilityChanged && (
                                <label className="flex items-start gap-3 rounded-md bg-brand-blue-light p-3 text-sm text-brand-blue">
                                    <input
                                        type="checkbox"
                                        name="confirmed"
                                        value="1"
                                        className="mt-0.5 accent-brand-blue"
                                        checked={confirmed}
                                        onChange={(event) =>
                                            setConfirmed(event.target.checked)
                                        }
                                    />
                                    Confirm vehicle availability will change to{' '}
                                    {status}. Existing journeys are preserved.
                                </label>
                            )}
                            <div role="alert">
                                <InputError
                                    message={
                                        errors.assignment_token ??
                                        errors.confirmed ??
                                        errors.version ??
                                        errors.owner_delivery_staff_id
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
                                    disabled={
                                        processing ||
                                        (managesAvailability &&
                                            (!availabilityChanged ||
                                                !confirmed)) ||
                                        (!vehicle && drivers.length === 0)
                                    }
                                >
                                    {vehicle
                                        ? 'Save changes'
                                        : 'Register vehicle'}
                                </Button>
                            </DialogFooter>
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}

export default function VehicleRegistry({
    vehicles,
    filters,
    drivers,
    role,
}: RegistryProps & { role: 'admin' | 'manager' | 'supervisor' }) {
    const [dialog, setDialog] = useState<Vehicle | 'create' | null>(null);
    const canManage = role !== 'manager';
    const title = role === 'supervisor' ? 'Vehicles & Drivers' : 'Vehicles';
    const index = {
        admin: adminIndex,
        manager: managerIndex,
        supervisor: supervisorIndex,
    }[role];

    return (
        <div className="mx-auto grid max-w-5xl gap-6 text-soft-black">
            <Head title={title} />
            <div className="flex flex-wrap items-start justify-between gap-4">
                <div className="grid gap-1">
                    <h1 className="text-2xl font-bold tracking-tight text-brand-blue sm:text-3xl">
                        {title}
                    </h1>
                    <p className="text-sm text-ash-500">
                        Vehicle availability is separate from Driver
                        availability and journey eligibility.
                    </p>
                </div>
                {role === 'admin' && (
                    <Button
                        className={primary}
                        onClick={() => setDialog('create')}
                    >
                        <Plus aria-hidden="true" />
                        Register vehicle
                    </Button>
                )}
            </div>
            <Form
                action={index()}
                key={JSON.stringify(filters)}
                className="flex flex-wrap items-end gap-3 rounded-lg border border-ash-200 bg-white p-4"
            >
                <div className="grid w-full max-w-sm gap-2">
                    <Label htmlFor="vehicle-search">
                        Search registration or Driver
                    </Label>
                    <Input
                        id="vehicle-search"
                        name="search"
                        defaultValue={filters.search}
                        maxLength={160}
                    />
                </div>
                <div className="grid gap-2">
                    <Label htmlFor="vehicle-filter">Availability</Label>
                    <select
                        id="vehicle-filter"
                        className={select}
                        name="status"
                        defaultValue={filters.status}
                    >
                        <option value="">All statuses</option>
                        <StatusOptions />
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
                    <caption className="sr-only">Vehicle registry</caption>
                    <thead className="bg-brand-blue text-white">
                        <tr>
                            <th scope="col" className="px-4 py-3 text-left">
                                Registration
                            </th>
                            <th scope="col" className="px-4 py-3">
                                Driver
                            </th>
                            <th scope="col" className="px-4 py-3">
                                Stored availability
                            </th>
                            {canManage && (
                                <th scope="col" className="px-4 py-3">
                                    Actions
                                </th>
                            )}
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-ash-200">
                        {vehicles.data.map((vehicle) => (
                            <tr key={vehicle.vehicle_id}>
                                <th
                                    scope="row"
                                    className="px-4 py-3 text-left font-medium break-all"
                                >
                                    {vehicle.number}
                                </th>
                                <td className="px-4 py-3 break-words">
                                    {vehicle.driver_name}
                                </td>
                                <td className="px-4 py-3">
                                    <span
                                        className={
                                            vehicle.status === 'available'
                                                ? 'rounded-md bg-emerald-50 px-2 py-1 font-medium text-emerald-800'
                                                : 'rounded-md bg-ash-100 px-2 py-1 font-medium text-soft-black'
                                        }
                                    >
                                        {vehicle.status === 'available'
                                            ? 'Available'
                                            : 'Unavailable'}
                                    </span>
                                </td>
                                {canManage && (
                                    <td className="px-4 py-3">
                                        <Button
                                            variant="outline"
                                            className={outline}
                                            size="sm"
                                            aria-label={`${role === 'admin' ? 'Edit registration for' : 'Change availability for'} ${vehicle.number}`}
                                            onClick={() => setDialog(vehicle)}
                                        >
                                            {role === 'admin'
                                                ? 'Edit number'
                                                : 'Change availability'}
                                        </Button>
                                    </td>
                                )}
                            </tr>
                        ))}
                        {!vehicles.data.length && (
                            <tr>
                                <td
                                    colSpan={canManage ? 4 : 3}
                                    className="px-4 py-10 text-ash-500"
                                >
                                    No vehicles match these filters.
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>
            <nav
                aria-label="Vehicle registry pages"
                className="flex flex-wrap items-center justify-between gap-3 text-sm"
            >
                <p>
                    {vehicles.total}{' '}
                    {vehicles.total === 1 ? 'vehicle' : 'vehicles'} · Page{' '}
                    {vehicles.current_page} of {vehicles.last_page}
                </p>
                <div className="flex gap-2">
                    {vehicles.prev_page_url ? (
                        <Button variant="outline" className={outline} asChild>
                            <Link href={vehicles.prev_page_url} preserveScroll>
                                Previous
                            </Link>
                        </Button>
                    ) : (
                        <Button variant="outline" className={outline} disabled>
                            Previous
                        </Button>
                    )}
                    {vehicles.next_page_url ? (
                        <Button variant="outline" className={outline} asChild>
                            <Link href={vehicles.next_page_url} preserveScroll>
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
            {canManage && dialog && (
                <VehicleDialog
                    vehicle={dialog === 'create' ? null : dialog}
                    drivers={drivers}
                    mode={role}
                    close={() => setDialog(null)}
                />
            )}
        </div>
    );
}
