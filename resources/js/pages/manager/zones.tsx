import AccountPanel from '@/components/accounts/account-panel';
import CreateZonePanel from '@/components/accounts/create-zone-panel';
import { AccountFilterChip } from '@/components/accounts/account-filter-chips';
import AccountSearchInput from '@/components/accounts/account-search-input';
import DirectoryPage from '@/components/application/directory-page';
import { Head, Link, router, useForm } from '@inertiajs/react';
import {
    CalendarDays,
    Expand,
    MapPinned,
    Pencil,
    Plus,
    UserRoundPlus,
} from 'lucide-react';
import {
    useEffect,
    useState,
    type ComponentProps,
    type FormEvent,
    type ReactNode,
} from 'react';
import { toast } from 'sonner';
import ZoneController from '@/actions/App/Http/Controllers/Manager/ZoneController';
import SearchOptions from '@/components/accounts/search-options';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type Zone = {
    zone_id: string;
    zone_name: string;

    version: string;
    current_supervisors: string[];
    current_assignment: Assignment | null;
    assignment_state: string;
    last_assignment: Pick<Assignment, 'effective_from' | 'effective_to'> | null;
};
type ZoneTarget = Pick<Zone, 'zone_id' | 'zone_name'>;
type Assignment = {
    assignment_id: string;
    supervisor_name: string;
    effective_from: string;
    effective_to: string | null;
    status: string;
    assigned_at: string;
    version: string;
    manager_name?: string;
    description: string | null;
    effective: boolean;
    can_renew: boolean;
    renewed: boolean;
    renewed_from_assignment_id: string | null;
    cancelled_at: string | null;
    cancelled_by_name?: string | null;
    cancellation_reason: string | null;
};
type Details = { zone: Zone; assignments: Assignment[] };
type Props = {
    migrationRequired?: boolean;
    zones: {
        data: Zone[];
        total: number;
        current_page: number;
        last_page: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    supervisors: { user_id: string; name: string; email: string }[];
    today: string;
    filters: { search: string; assignment: string };
    counts: { all: number; assigned: number; unassigned: number };
    notice?: string;
    createdZone: ZoneTarget | null;
};

function AssignmentDateInput(props: ComponentProps<typeof Input>) {
    return (
        <div className="relative min-w-0">
            <Input
                {...props}
                type="date"
                className={`relative block w-full min-w-0 [color-scheme:light] ${
                    props.readOnly
                        ? 'bg-ash-50 pr-3 text-ash-600 [&::-webkit-calendar-picker-indicator]:hidden'
                        : 'bg-white pr-10 [&::-webkit-calendar-picker-indicator]:absolute [&::-webkit-calendar-picker-indicator]:inset-y-0 [&::-webkit-calendar-picker-indicator]:right-0 [&::-webkit-calendar-picker-indicator]:m-0 [&::-webkit-calendar-picker-indicator]:h-full [&::-webkit-calendar-picker-indicator]:w-10 [&::-webkit-calendar-picker-indicator]:cursor-pointer [&::-webkit-calendar-picker-indicator]:opacity-0'
                }`}
            />
            {!props.readOnly && (
                <CalendarDays
                    aria-hidden="true"
                    className="pointer-events-none absolute top-1/2 right-3 size-4 -translate-y-1/2 text-ash-500"
                />
            )}
        </div>
    );
}

function Modal({
    open,
    close,
    title,
    description,
    children,
    wide = false,
}: {
    open: boolean;
    close: () => void;
    title: string;
    description: string;
    children: ReactNode;
    wide?: boolean;
}) {
    return (
        <Dialog
            open={open}
            onOpenChange={(value) => {
                if (!value) close();
            }}
        >
            <DialogContent
                className={`application-shell flex max-h-[90dvh] flex-col overflow-hidden rounded-2xl border-ash-200 bg-white p-6 text-soft-black shadow-xl ${wide ? 'sm:max-w-5xl' : 'sm:max-w-xl'} [&>button]:text-ash-500`}
            >
                <DialogHeader>
                    <DialogTitle className="pr-8 text-xl font-semibold text-brand-blue">
                        {title}
                    </DialogTitle>
                    <DialogDescription className="text-ash-600">
                        {description}
                    </DialogDescription>
                </DialogHeader>
                <div className="account-dialog-scroll min-h-0 overflow-y-auto overscroll-contain p-1">
                    {children}
                </div>
            </DialogContent>
        </Dialog>
    );
}

function Errors({ errors }: { errors: Record<string, string> }) {
    return Object.keys(errors).length > 0 ? (
        <div
            role="alert"
            className="space-y-1 rounded-lg border border-brand-red/25 bg-brand-red-light p-3 text-sm text-brand-red"
        >
            {Object.entries(errors).map(([field, message]) => (
                <p key={field}>{message}</p>
            ))}
        </div>
    ) : null;
}

const statusClass: Record<string, string> = {
    active: 'bg-green-50 text-green-700',
    scheduled: 'bg-brand-blue-light text-brand-blue',
    ended: 'bg-ash-100 text-ash-600',
    cancelled: 'bg-brand-red-light text-brand-red',
};

export default function Zones({
    migrationRequired,
    zones,
    supervisors,
    today,
    filters,
    counts,
    notice,
}: Props) {
    const [search, setSearch] = useState(filters.search);
    const [assignmentFilter, setAssignmentFilter] = useState(
        filters.assignment,
    );
    const [loading, setLoading] = useState(false);
    const [busy, setBusy] = useState<string | null>(null);
    const [editor, setEditor] = useState<Zone | 'new' | null>(null);
    const [details, setDetails] = useState<Details | null>(null);
    const [historyFilter, setHistoryFilter] = useState('all');
    const history = (details?.assignments ?? [])
        .filter(
            (assignment) =>
                historyFilter === 'all' || assignment.status === historyFilter,
        )
        .sort(
            (a, b) =>
                Number(b.effective) - Number(a.effective) ||
                Number(b.status === 'active') - Number(a.status === 'active') ||
                new Date(b.assigned_at).getTime() -
                    new Date(a.assigned_at).getTime(),
        );
    const [assignZone, setAssignZone] = useState<ZoneTarget | null>(null);
    const [change, setChange] = useState<{
        zone: ZoneTarget;
        assignment: Assignment;
        cancel: boolean;
    } | null>(null);
    const zoneForm = useForm({
        zone_name: '',

        expected_version: '',
    });
    const assignmentForm = useForm({
        supervisor_id: '',
        effective_from: today,
        effective_to: '',
        confirmed: false,
    });
    const changeForm = useForm({
        expected_version: '',
        effective_to: today,
        confirmed: false,
        reason: '',
    });

    useEffect(() => {
        setSearch(filters.search);
        setAssignmentFilter(filters.assignment);
    }, [filters.search, filters.assignment]);
    useEffect(() => {
        if (notice && editor !== 'new')
            toast(notice, {
                id: 'manager-zone-notice',
                position: 'bottom-right',
                style: {
                    background: '#fff',
                    color: 'var(--color-soft-black)',
                    border: '1px solid var(--color-ash-200)',
                    borderLeft: '4px solid var(--color-brand-blue)',
                },
            });
    }, [notice, editor]);

    function filter(nextSearch = search, nextAssignment = assignmentFilter) {
        setLoading(true);
        router.get(
            ZoneController.index.url(),
            { search: nextSearch, assignment: nextAssignment },
            {
                preserveState: true,
                preserveScroll: true,
                replace: true,
                onFinish: () => setLoading(false),
            },
        );
    }

    function edit(zone: Zone | 'new') {
        zoneForm.clearErrors();
        zoneForm.setData(
            zone === 'new'
                ? { zone_name: '', expected_version: '' }
                : {
                      zone_name: zone.zone_name,

                      expected_version: zone.version,
                  },
        );
        setEditor(zone);
    }
    function saveZone(event: FormEvent) {
        event.preventDefault();
        if (!editor || editor === 'new') return;
        zoneForm.put(ZoneController.update.url(editor.zone_id), {
            preserveScroll: true,
            onSuccess: () => setEditor(null),
        });
    }
    async function show(zone: ZoneTarget) {
        setBusy(zone.zone_id);
        try {
            const response = await fetch(
                ZoneController.show.url(zone.zone_id),
                { headers: { Accept: 'application/json' }, cache: 'no-store' },
            );
            if (!response.ok) throw new Error('Unable to load zone details.');
            setHistoryFilter('all');
            setDetails((await response.json()) as Details);
        } catch {
            toast.error('Unable to load zone details. Please retry.', {
                id: 'zone-details-error',
            });
        } finally {
            setBusy(null);
        }
    }
    function assign(zone: ZoneTarget) {
        assignmentForm.clearErrors();
        assignmentForm.setData({
            supervisor_id: '',
            effective_from: today,
            effective_to: '',
            confirmed: false,
        });
        setDetails(null);
        setAssignZone(zone);
    }
    function saveAssignment(event: FormEvent) {
        event.preventDefault();
        if (!assignZone) return;
        assignmentForm.post(ZoneController.assign.url(assignZone.zone_id), {
            preserveScroll: true,
            onSuccess: () => setAssignZone(null),
        });
    }
    function changeAssignment(
        zone: ZoneTarget,
        assignment: Assignment,
        cancel: boolean,
    ) {
        changeForm.clearErrors();
        changeForm.setData({
            expected_version: assignment.version,
            effective_to: new Date(
                new Date(`${assignment.effective_to}T12:00:00Z`).getTime() +
                    86400000,
            )
                .toISOString()
                .slice(0, 10),
            confirmed: false,
            reason: '',
        });
        setChange({ zone, assignment, cancel });
        setDetails(null);
    }
    function saveChange(event: FormEvent) {
        event.preventDefault();
        if (!change) return;
        changeForm.transform((data) =>
            change.cancel
                ? {
                      expected_version: data.expected_version,
                      confirmed: data.confirmed,
                      reason: data.reason,
                  }
                : {
                      expected_version: data.expected_version,
                      confirmed: data.confirmed,
                      effective_to: data.effective_to,
                  },
        );
        const url = change.cancel
            ? ZoneController.cancel.url([
                  change.zone.zone_id,
                  change.assignment.assignment_id,
              ])
            : ZoneController.renew.url([
                  change.zone.zone_id,
                  change.assignment.assignment_id,
              ]);
        changeForm.post(url, {
            preserveScroll: true,
            onSuccess: () => setChange(null),
        });
    }

    if (migrationRequired) {
        return (
            <>
                <Head title="Zone Management" />
                <div className="space-y-3">
                    <h1 className="text-2xl font-semibold text-brand-blue">
                        Zone Management
                    </h1>
                    <p className="rounded-xl border border-ash-200 bg-white p-5 text-ash-600">
                        Zone Management is temporarily unavailable while the
                        Supervisor assignment upgrade awaits review. Existing
                        records are preserved. Contact the administrator to
                        complete the approved upgrade.
                    </p>
                </div>
            </>
        );
    }

    return (
        <>
            <Head title="Zone Management" />
            <DirectoryPage>
                <header className="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <h1 className="text-2xl font-semibold tracking-tight text-brand-blue md:text-3xl">
                            Zone Management
                        </h1>
                    </div>
                    <Button onClick={() => edit('new')}>
                        <Plus aria-hidden="true" /> Create zone
                    </Button>
                </header>
                <form
                    onSubmit={(event) => {
                        event.preventDefault();
                        filter();
                    }}
                    aria-label="Zone filters"
                    className="space-y-3 rounded-xl border border-ash-200 bg-white p-4"
                >
                    <div
                        role="group"
                        aria-label="Filter zones by Supervisor assignment"
                        className="flex flex-wrap gap-2"
                    >
                        {(
                            [
                                ['', 'All', counts.all],
                                ['assigned', 'Assigned', counts.assigned],
                                ['unassigned', 'Unassigned', counts.unassigned],
                            ] as const
                        ).map(([value, label, count]) => (
                            <AccountFilterChip
                                key={value}
                                label={label}
                                count={count}
                                selected={assignmentFilter === value}
                                disabled={false}
                                onClick={() => {
                                    setAssignmentFilter(value);
                                    filter(filters.search, value);
                                }}
                            />
                        ))}
                    </div>
                    <div className="space-y-1">
                        <Label htmlFor="zone-search">Search zones</Label>
                        <AccountSearchInput
                            id="zone-search"
                            placeholder="Search by zone name"
                            value={search}
                            appliedValue={filters.search}
                            loading={loading}
                            onChange={setSearch}
                            onClear={() => {
                                setSearch('');
                                filter('', assignmentFilter);
                            }}
                        />
                    </div>
                </form>
                <section
                    aria-label="Zones"
                    className="application-results grid content-start items-start gap-4 px-1 pb-2 md:grid-cols-2 2xl:grid-cols-3"
                >
                    {zones.data.map((zone) => (
                        <article
                            key={zone.zone_id}
                            className="@container min-w-0 space-y-3 rounded-xl border border-ash-200 bg-white p-4 transition-colors"
                        >
                            <div className="grid min-w-0 gap-4 @sm:grid-cols-2">
                                <header className="flex min-w-0 gap-3">
                                    <span className="flex size-14 shrink-0 items-center justify-center rounded-full bg-brand-blue-light text-brand-blue">
                                        <MapPinned
                                            aria-hidden="true"
                                            className="size-6"
                                        />
                                    </span>
                                    <div className="min-w-0">
                                        <h2 className="font-semibold break-words">
                                            {zone.zone_name}
                                        </h2>
                                        <div className="mt-1 flex flex-wrap items-center gap-2">
                                            <span
                                                className={
                                                    'inline-flex rounded-md px-2.5 py-1 text-xs font-medium capitalize ' +
                                                    (zone.current_supervisors
                                                        .length > 1
                                                        ? 'bg-brand-red-light text-brand-red'
                                                        : (statusClass[
                                                              zone
                                                                  .assignment_state
                                                          ] ??
                                                          'bg-ash-100 text-ash-600'))
                                                }
                                            >
                                                {zone.current_supervisors
                                                    .length > 1
                                                    ? 'Needs review'
                                                    : zone.assignment_state}
                                            </span>
                                        </div>
                                    </div>
                                </header>
                                <div className="min-w-0 space-y-2">
                                    <p
                                        className={
                                            zone.current_supervisors.length > 1
                                                ? 'text-sm font-medium break-words text-brand-red'
                                                : 'text-sm font-medium break-words text-brand-blue'
                                        }
                                    >
                                        {zone.current_supervisors.length > 1
                                            ? 'Conflicting assignments — review required'
                                            : (zone.current_supervisors[0] ??
                                              'Unassigned')}
                                    </p>
                                    <dl className="grid grid-cols-2 gap-3 text-sm">
                                        <div className="min-w-0">
                                            <dt className="text-xs text-ash-600">
                                                Start date
                                            </dt>
                                            <dd className="mt-1 font-medium">
                                                {(
                                                    zone.current_assignment ??
                                                    zone.last_assignment
                                                )?.effective_from ?? '—'}
                                            </dd>
                                        </div>
                                        <div className="min-w-0">
                                            <dt className="text-xs text-ash-600">
                                                End date
                                            </dt>
                                            <dd className="mt-1 font-medium">
                                                {(
                                                    zone.current_assignment ??
                                                    zone.last_assignment
                                                )?.effective_to ?? '—'}
                                            </dd>
                                        </div>
                                    </dl>
                                </div>
                            </div>
                            <div className="flex flex-wrap gap-2 border-t border-ash-100 pt-3">
                                <Button
                                    size="sm"
                                    className="bg-brand-blue text-white hover:bg-brand-blue-hover"
                                    onClick={() => edit(zone)}
                                    aria-label={`Edit ${zone.zone_name}`}
                                >
                                    <Pencil
                                        aria-hidden="true"
                                        className="size-4"
                                    />
                                    Edit
                                </Button>
                                {zone.current_supervisors.length === 0 && (
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        onClick={() => assign(zone)}
                                    >
                                        <UserRoundPlus
                                            aria-hidden="true"
                                            className="size-4"
                                        />
                                        Assign Supervisor
                                    </Button>
                                )}
                                {zone.current_assignment?.can_renew && (
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        onClick={() =>
                                            changeAssignment(
                                                zone,
                                                zone.current_assignment!,
                                                false,
                                            )
                                        }
                                    >
                                        Renew
                                    </Button>
                                )}
                                {zone.current_assignment?.effective && (
                                    <Button
                                        size="sm"
                                        variant="destructive"
                                        onClick={() =>
                                            changeAssignment(
                                                zone,
                                                zone.current_assignment!,
                                                true,
                                            )
                                        }
                                    >
                                        Cancel Assignment
                                    </Button>
                                )}
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    className="ml-auto gap-2 text-brand-blue hover:bg-brand-blue-light"
                                    id={`zone-details-${zone.zone_id}`}
                                    aria-label={`Assignment history for ${zone.zone_name}`}
                                    onClick={() => void show(zone)}
                                    disabled={busy === zone.zone_id}
                                >
                                    {busy === zone.zone_id
                                        ? 'Loading...'
                                        : 'Assignment history'}
                                    <Expand
                                        aria-hidden="true"
                                        className="size-4"
                                    />
                                </Button>
                            </div>
                        </article>
                    ))}
                </section>
                {zones.data.length === 0 && (
                    <p className="rounded-xl border border-ash-200 bg-white p-6 text-ash-600">
                        No zones match your filters.
                    </p>
                )}
                <div className="flex items-center justify-between gap-3 text-sm text-ash-600">
                    <span>
                        {zones.total} zones · Page {zones.current_page} of{' '}
                        {zones.last_page}
                    </span>
                    <div className="flex gap-2">
                        {zones.prev_page_url && (
                            <Button variant="outline" asChild>
                                <Link href={zones.prev_page_url}>Previous</Link>
                            </Button>
                        )}
                        {zones.next_page_url && (
                            <Button variant="outline" asChild>
                                <Link href={zones.next_page_url}>Next</Link>
                            </Button>
                        )}
                    </div>
                </div>
            </DirectoryPage>

            {editor === 'new' && (
                <CreateZonePanel
                    today={today}
                    supervisors={supervisors}
                    onClose={() => {
                        setEditor(null);
                        router.reload({
                            only: ['zones', 'counts', 'supervisors'],
                        });
                    }}
                    onComplete={() => {
                        setEditor(null);
                        router.reload({
                            only: ['zones', 'counts', 'supervisors'],
                        });
                    }}
                />
            )}
            <AccountPanel
                open={editor !== null && editor !== 'new'}
                onOpenChange={(open) => {
                    if (!open && !zoneForm.processing) setEditor(null);
                }}
                title="Edit zone"
                description="Zone names must be unique. All zones deliver on Monday."
                formId="edit-zone-form"
                onSubmit={saveZone}
                footer={
                    <>
                        <Button
                            type="button"
                            variant="outline"
                            disabled={zoneForm.processing}
                            onClick={() => setEditor(null)}
                        >
                            Cancel
                        </Button>
                        <Button
                            type="submit"
                            form="edit-zone-form"
                            disabled={
                                zoneForm.processing ||
                                !zoneForm.data.zone_name.trim()
                            }
                        >
                            {zoneForm.processing ? 'Saving...' : 'Save changes'}
                        </Button>
                    </>
                }
            >
                <div className="space-y-1">
                    <Label htmlFor="zone-name">Zone name</Label>
                    <Input
                        id="zone-name"
                        autoFocus
                        maxLength={160}
                        required
                        value={zoneForm.data.zone_name}
                        onChange={(event) =>
                            zoneForm.setData('zone_name', event.target.value)
                        }
                    />
                </div>

                <Errors errors={zoneForm.errors} />
            </AccountPanel>
            <Modal
                open={assignZone !== null}
                close={() => {
                    if (!assignmentForm.processing) setAssignZone(null);
                }}
                title="Assign Supervisor"
                description={assignZone?.zone_name ?? ''}
            >
                <form onSubmit={saveAssignment} className="space-y-4">
                    <div className="space-y-1">
                        <Label htmlFor="assignment-supervisor">
                            Supervisor
                        </Label>
                        <SearchOptions
                            id="assignment-supervisor"
                            value={assignmentForm.data.supervisor_id}
                            options={supervisors.map((person) => ({
                                value: person.user_id,
                                label: `${person.name} — ${person.email}`,
                            }))}
                            placeholder="Search verified Supervisors"
                            onChange={(value) =>
                                assignmentForm.setData('supervisor_id', value)
                            }
                        />
                        {supervisors.length === 0 && (
                            <p className="text-sm text-ash-600">
                                No unassigned, active and fully verified
                                Supervisors are available.
                            </p>
                        )}
                    </div>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="space-y-1">
                            <Label htmlFor="assignment-start">
                                Effective from
                            </Label>
                            <AssignmentDateInput
                                id="assignment-start"
                                required
                                readOnly
                                min={today}
                                max={today}
                                value={assignmentForm.data.effective_from}
                                onChange={(event) =>
                                    assignmentForm.setData(
                                        'effective_from',
                                        event.target.value,
                                    )
                                }
                            />
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="assignment-end">Effective to</Label>
                            <AssignmentDateInput
                                id="assignment-end"
                                required
                                min={assignmentForm.data.effective_from}
                                value={assignmentForm.data.effective_to}
                                onChange={(event) =>
                                    assignmentForm.setData(
                                        'effective_to',
                                        event.target.value,
                                    )
                                }
                            />
                        </div>
                    </div>
                    <p className="text-sm text-ash-600">
                        Dates are inclusive. A Supervisor and a zone can each
                        have only one assignment at a time. New assignments must
                        start today.
                    </p>
                    <div className="flex items-center gap-2">
                        <Checkbox
                            id="confirm-assignment"
                            checked={assignmentForm.data.confirmed}
                            onCheckedChange={(value) =>
                                assignmentForm.setData(
                                    'confirmed',
                                    value === true,
                                )
                            }
                        />
                        <Label htmlFor="confirm-assignment">
                            I confirm this Supervisor assignment
                        </Label>
                    </div>
                    <Errors errors={assignmentForm.errors} />
                    <div className="flex justify-end gap-2">
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => setAssignZone(null)}
                            disabled={assignmentForm.processing}
                        >
                            Cancel
                        </Button>
                        <Button
                            disabled={
                                assignmentForm.processing ||
                                !assignmentForm.data.confirmed ||
                                !assignmentForm.data.supervisor_id
                            }
                        >
                            {assignmentForm.processing
                                ? 'Saving...'
                                : 'Assign Supervisor'}
                        </Button>
                    </div>
                </form>
            </Modal>
            <Modal
                open={details !== null}
                wide
                close={() => setDetails(null)}
                title={details?.zone.zone_name ?? 'Zone details'}
                description={
                    details
                        ? `Monday delivery · Supervisor assignment history`
                        : ''
                }
            >
                <div className="space-y-4">
                    <div
                        role="group"
                        aria-label="Filter assignment history"
                        className="flex flex-wrap gap-2"
                    >
                        {[
                            'all',
                            'active',
                            'scheduled',
                            'ended',
                            'cancelled',
                        ].map((status) => (
                            <Button
                                key={status}
                                type="button"
                                size="sm"
                                variant="outline"
                                aria-pressed={historyFilter === status}
                                className={
                                    historyFilter === status
                                        ? 'border-brand-blue bg-brand-blue text-white hover:bg-brand-blue-hover hover:text-white'
                                        : 'text-brand-blue hover:bg-brand-blue-light'
                                }
                                onClick={() => setHistoryFilter(status)}
                            >
                                {status === 'all'
                                    ? 'All'
                                    : status.charAt(0).toUpperCase() +
                                      status.slice(1)}
                            </Button>
                        ))}
                    </div>
                    {history.length === 0 && (
                        <p className="text-sm text-ash-600">
                            {details?.assignments.length === 0
                                ? 'No Supervisor assignments recorded.'
                                : 'No assignments match this filter.'}
                        </p>
                    )}
                    {details &&
                        history.map((assignment) => (
                            <article
                                key={assignment.assignment_id}
                                className="w-full min-w-0 space-y-3 rounded-xl border border-ash-200 p-4 sm:p-5"
                            >
                                <div className="grid min-w-0 gap-3 sm:grid-cols-2">
                                    <div className="flex min-w-0 flex-wrap items-start gap-2">
                                        <h3 className="min-w-0 font-semibold break-words text-brand-blue">
                                            {assignment.supervisor_name}
                                        </h3>
                                        <span
                                            className={`rounded-md px-2 py-1 text-xs font-medium capitalize ${statusClass[assignment.status]}`}
                                        >
                                            {assignment.status}
                                        </span>
                                    </div>
                                    <dl className="grid grid-cols-2 gap-3 text-sm">
                                        <div className="min-w-0">
                                            <dt className="text-xs text-ash-600">
                                                Start date
                                            </dt>
                                            <dd className="mt-1 font-medium">
                                                {assignment.effective_from}
                                            </dd>
                                        </div>
                                        <div className="min-w-0">
                                            <dt className="text-xs text-ash-600">
                                                End date
                                            </dt>
                                            <dd className="mt-1 font-medium">
                                                {assignment.effective_to ?? '—'}
                                            </dd>
                                        </div>
                                    </dl>
                                </div>
                                <dl className="grid gap-x-6 gap-y-2 text-sm sm:grid-cols-2">
                                    <div className="flex min-w-0 flex-wrap items-baseline gap-x-2">
                                        <dt className="text-xs text-ash-600">
                                            Assigned Manager
                                        </dt>
                                        <dd className="break-words">
                                            {assignment.manager_name}
                                        </dd>
                                    </div>
                                    <div className="flex min-w-0 flex-wrap items-baseline gap-x-2">
                                        <dt className="text-xs text-ash-600">
                                            Created
                                        </dt>
                                        <dd>
                                            {new Date(
                                                assignment.assigned_at,
                                            ).toLocaleString('en-GB', {
                                                timeZone: 'Asia/Colombo',
                                            })}
                                        </dd>
                                    </div>
                                    {assignment.description && (
                                        <div className="grid min-w-0 gap-x-3 gap-y-1 sm:col-span-2 sm:grid-cols-[9rem_minmax(0,1fr)]">
                                            <dt className="text-ash-600">
                                                Description
                                            </dt>
                                            <dd className="break-words">
                                                {assignment.description}
                                            </dd>
                                        </div>
                                    )}
                                    {assignment.renewed_from_assignment_id && (
                                        <div className="grid min-w-0 gap-x-3 gap-y-1 sm:col-span-2 sm:grid-cols-[9rem_minmax(0,1fr)]">
                                            <dt className="text-ash-600">
                                                Renewed from assignment
                                            </dt>
                                            <dd className="break-all">
                                                {
                                                    assignment.renewed_from_assignment_id
                                                }
                                            </dd>
                                        </div>
                                    )}
                                    {assignment.renewed && (
                                        <div className="sm:col-span-2">
                                            <dd className="text-brand-blue">
                                                Renewal recorded; original dates
                                                preserved.
                                            </dd>
                                        </div>
                                    )}
                                    {!assignment.effective &&
                                        assignment.status === 'scheduled' && (
                                            <div className="sm:col-span-2">
                                                <dd>
                                                    Renewal begins on{' '}
                                                    {assignment.effective_from}.
                                                </dd>
                                            </div>
                                        )}
                                    {assignment.cancelled_at && (
                                        <div className="grid min-w-0 gap-x-3 gap-y-1 sm:col-span-2 sm:grid-cols-[9rem_minmax(0,1fr)]">
                                            <dt className="text-ash-600">
                                                Cancellation
                                            </dt>
                                            <dd className="break-words">
                                                {assignment.cancellation_reason}
                                            </dd>
                                            <dd className="sm:col-start-2">
                                                {new Date(
                                                    assignment.cancelled_at,
                                                ).toLocaleString('en-GB', {
                                                    timeZone: 'Asia/Colombo',
                                                })}{' '}
                                                · {assignment.cancelled_by_name}
                                            </dd>
                                        </div>
                                    )}
                                </dl>
                                {assignment.effective &&
                                    assignment.can_renew && (
                                        <div className="flex flex-wrap gap-2 border-t border-ash-100 pt-3">
                                            <Button
                                                size="sm"
                                                variant="outline"
                                                onClick={() =>
                                                    changeAssignment(
                                                        details.zone,
                                                        assignment,
                                                        false,
                                                    )
                                                }
                                            >
                                                Renew
                                            </Button>
                                        </div>
                                    )}
                            </article>
                        ))}
                </div>
            </Modal>
            <Modal
                open={change !== null}
                close={() => {
                    if (!changeForm.processing) setChange(null);
                }}
                title={
                    change?.cancel ? 'Cancel assignment' : 'Renew assignment'
                }
                description={`${change?.assignment.supervisor_name ?? ''} — ${change?.zone.zone_name ?? ''}`}
            >
                <form onSubmit={saveChange} className="space-y-4">
                    {!change?.cancel && (
                        <div className="space-y-1">
                            <Label htmlFor="close-date">New end date</Label>
                            <AssignmentDateInput
                                id="close-date"
                                required
                                min={
                                    change?.assignment.effective_to
                                        ? new Date(
                                              new Date(
                                                  `${change.assignment.effective_to}T12:00:00Z`,
                                              ).getTime() + 86400000,
                                          )
                                              .toISOString()
                                              .slice(0, 10)
                                        : today
                                }
                                value={changeForm.data.effective_to}
                                onChange={(event) =>
                                    changeForm.setData(
                                        'effective_to',
                                        event.target.value,
                                    )
                                }
                            />
                            <p className="text-sm text-ash-600">
                                The renewal starts the day after the original
                                end date, with the same Supervisor and zone.
                            </p>
                        </div>
                    )}
                    {change?.cancel && (
                        <div className="space-y-1">
                            <Label htmlFor="assignment-reason">Reason</Label>
                            <textarea
                                id="assignment-reason"
                                required
                                minLength={10}
                                maxLength={1000}
                                className="min-h-24 w-full rounded-lg border border-ash-200 bg-white p-3 text-sm"
                                value={changeForm.data.reason}
                                onChange={(event) =>
                                    changeForm.setData(
                                        'reason',
                                        event.target.value,
                                    )
                                }
                            />
                        </div>
                    )}
                    <div className="flex items-center gap-2">
                        <Checkbox
                            id="confirm-close"
                            checked={changeForm.data.confirmed}
                            onCheckedChange={(value) =>
                                changeForm.setData('confirmed', value === true)
                            }
                        />
                        <Label htmlFor="confirm-close">
                            I confirm this change. Assignment history will be
                            preserved.
                        </Label>
                    </div>
                    <Errors errors={changeForm.errors} />
                    <div className="flex justify-end gap-2">
                        <Button
                            type="button"
                            variant="outline"
                            disabled={changeForm.processing}
                            onClick={() => setChange(null)}
                        >
                            Keep assignment
                        </Button>
                        <Button
                            disabled={
                                changeForm.processing ||
                                !changeForm.data.confirmed ||
                                (change?.cancel &&
                                    changeForm.data.reason.trim().length < 10)
                            }
                            variant={change?.cancel ? 'destructive' : 'default'}
                        >
                            {changeForm.processing
                                ? 'Saving...'
                                : change?.cancel
                                  ? 'Cancel assignment'
                                  : 'Confirm renewal'}
                        </Button>
                    </div>
                </form>
            </Modal>
        </>
    );
}
