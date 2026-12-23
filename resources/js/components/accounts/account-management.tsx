import { Head, router, useForm, usePage } from '@inertiajs/react';
import type { Auth } from '@/types/auth';
import {
    Check,
    Circle,
    Expand,
    Pencil,
    ShieldCheck,
    TriangleAlert,
    Plus,
    Search,
} from 'lucide-react';
import { FormEvent, useEffect, useState } from 'react';
import { toast } from 'sonner';
import SearchOptions from '@/components/accounts/search-options';
import AccountController from '@/actions/App/Http/Controllers/Admin/AccountController';
import AccountLifecycleController from '@/actions/App/Http/Controllers/Admin/AccountLifecycleController';
import StaffAccountController from '@/actions/App/Http/Controllers/Manager/StaffAccountController';
import ZoneStaffController from '@/actions/App/Http/Controllers/Supervisor/ZoneStaffController';
import { Avatar, AvatarImage, AvatarFallback } from '@/components/ui/avatar';
import {
    Tooltip,
    TooltipContent,
    TooltipProvider,
    TooltipTrigger,
} from '@/components/ui/tooltip';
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

type Account = {
    user_id: string;
    name: string;
    email: string;
    role: string;
    account_status: string;
    email_verified_at: string | null;
    employee_code: string | null;
    contact_no: string | null;
    nic: string | null;
    description: string | null;
    address: string | null;
    zone_id: string | null;
    driver_zone_name: string | null;
    supervisor_zone_name?: string | null;
    vehicle_number: string | null;
    vehicle_status: string | null;
    password_set_at: string | null;
    profile_pic: string | null;
    has_profile_photo: boolean;
    setup_resend_available_at: number;
    latitude: string | number | null;
    longitude: string | number | null;
    profile_state: 'not_required' | 'incomplete' | 'pending' | 'complete';
    worker_zone_name: string | null;
    licence_no: string | null;
    two_factor_enabled: boolean;
};
type PageData = {
    data: Account[];
    current_page: number;
    last_page: number;
    total: number;
    prev_page_url: string | null;
    next_page_url: string | null;
};
type Filters = {
    search: string;
    role: string;
    status: string;
    zone_id: string;
};
const zoneRoles = ['supervisor', 'delivery_staff', 'outside_worker'];
const staffFields = {
    contact_no: '',
    nic: '',
    description: '',
    zone_id: '',
    address: '',
    licence_no: '',
    vehicle_number: '',
    vehicle_status: 'unavailable',
};

type Role = {
    value: string;
    label: string;
    employee_code_preview: string | null;
};

function showAccountNotice(value: unknown) {
    if (typeof value !== 'string' || value.length === 0) {
        return;
    }

    const needsAttention = /failed|not sent|could not/i.test(value);
    toast(value, {
        id: 'admin-account-notice',
        duration: 4500,
        position: 'bottom-right',
        style: {
            background: '#ffffff',
            color: 'var(--color-soft-black)',
            border: '1px solid var(--color-ash-200)',
            borderLeft: `4px solid var(--color-brand-${needsAttention ? 'red' : 'blue'})`,
            boxShadow: '0 8px 28px rgba(16, 35, 64, 0.14)',
        },
    });
}

export type AccountManagementProps = {
    accounts: PageData;
    filters: Filters;
    roles: Role[];
    zones: { zone_id: string; zone_name: string }[];
    notice?: string;
    emptyMessage?: string;
};

export default function AccountManagement({
    accounts,
    filters,
    roles,
    zones,
    notice,
    emptyMessage,
    scope = 'admin',
}: AccountManagementProps & { scope?: 'admin' | 'manager' | 'supervisor' }) {
    const admin = scope === 'admin';
    const manager = scope === 'manager';
    const readOnly = scope === 'supervisor';
    const indexUrl = readOnly
        ? ZoneStaffController.index.url()
        : manager
          ? StaffAccountController.index.url()
          : AccountController.index.url();
    const title = readOnly
        ? 'Zone Staff'
        : manager
          ? 'Company Staff Account'
          : 'User Accounts';
    const [clock, setClock] = useState(() => Date.now() / 1000);
    const [resending, setResending] = useState<string | null>(null);
    const [resendUntil, setResendUntil] = useState<Record<string, number>>({});
    const hasActiveCooldown =
        admin &&
        accounts.data.some(
            (account) =>
                Math.max(
                    account.setup_resend_available_at,
                    resendUntil[account.user_id] ?? 0,
                ) > clock,
        );
    useEffect(() => {
        if (!hasActiveCooldown) return;
        const interval = window.setInterval(
            () => setClock(Date.now() / 1000),
            1000,
        );
        return () => window.clearInterval(interval);
    }, [hasActiveCooldown]);
    const { auth } = usePage<{ auth: Auth }>().props;
    const photoRequired = auth.profile_photo_required;
    const [search, setSearch] = useState(filters.search);
    const [role, setRole] = useState(filters.role);
    const [status, setStatus] = useState(filters.status);
    const [zone, setZone] = useState(filters.zone_id);
    const [editing, setEditing] = useState<Account | null>(null);
    const [dialogOpen, setDialogOpen] = useState(false);
    const [detailsId, setDetailsId] = useState<string | null>(null);
    const [createStep, setCreateStep] = useState(1);
    const [confirmEdit, setConfirmEdit] = useState(false);
    const [loading, setLoading] = useState(false);
    const [lifecycleAccount, setLifecycleAccount] = useState<Account | null>(
        null,
    );
    const [warnings, setWarnings] = useState<string[]>([]);
    const [warningsLoading, setWarningsLoading] = useState(false);
    const [warningsFailed, setWarningsFailed] = useState(false);
    const lifecycleForm = useForm({
        expected_status: 'active',
        target_status: 'deactivated',
        reason: '',
        confirmed: false,
    });
    const form = useForm({
        name: '',
        email: '',
        role: '',
        confirmed: false,
        ...staffFields,
    });

    const worker = form.data.role === 'outside_worker';
    const driver = form.data.role === 'delivery_staff';
    const showStaff = Boolean(
        form.data.role &&
        form.data.role !== 'admin' &&
        (!editing || editing.employee_code),
    );
    const requiredMissing =
        !form.data.name.trim() ||
        !form.data.email.trim() ||
        !form.data.role ||
        (showStaff &&
            (((worker || driver) && !form.data.zone_id) ||
                (worker && !form.data.address.trim()) ||
                (!editing &&
                    (!form.data.contact_no.trim() ||
                        !form.data.nic.trim() ||
                        (driver &&
                            (!form.data.vehicle_number.trim() ||
                                !form.data.licence_no.trim()))))));

    useEffect(() => {
        showAccountNotice(notice);
    }, [notice]);

    useEffect(() => {
        setSearch(filters.search);
        setRole(filters.role);
        setStatus(filters.status);
        setZone(filters.zone_id);
    }, [filters.search, filters.role, filters.status, filters.zone_id]);

    function applyFilters(event?: FormEvent, selectedRole = role) {
        event?.preventDefault();
        setLoading(true);
        router.get(
            indexUrl,
            {
                search,
                role: selectedRole,
                ...(!readOnly
                    ? {
                          status,
                          zone_id:
                              manager || zoneRoles.includes(selectedRole)
                                  ? zone
                                  : '',
                      }
                    : {}),
            },
            {
                preserveState: true,
                replace: true,
                onFinish: () => setLoading(false),
            },
        );
    }

    function selectRole(selectedRole: string) {
        setRole(selectedRole);
        if (!manager && !zoneRoles.includes(selectedRole)) setZone('');
        applyFilters(undefined, selectedRole);
    }

    function clearFilters() {
        setSearch('');
        setRole('');
        setStatus('');
        setZone('');
        setLoading(true);
        router.get(
            indexUrl,
            {},
            {
                preserveState: true,
                replace: true,
                onFinish: () => setLoading(false),
            },
        );
    }

    function openCreate() {
        if (!admin) return;
        setCreateStep(1);
        setEditing(null);
        setConfirmEdit(false);
        form.setData({
            name: '',
            email: '',
            role: '',
            confirmed: false,
            ...staffFields,
        });
        form.clearErrors();
        setDialogOpen(true);
    }

    function openEdit(account: Account) {
        if (!admin) return;
        setDetailsId(null);
        setCreateStep(2);
        setEditing(account);
        setConfirmEdit(false);
        form.setData({
            ...staffFields,
            confirmed: false,
            contact_no: account.contact_no ?? '',
            nic: account.nic ?? '',
            description: account.description ?? '',
            zone_id: account.zone_id ?? '',
            address: account.address ?? '',
            licence_no: account.licence_no ?? '',
            name: account.name,
            email: account.email,
            role: account.role,
        });
        form.clearErrors();
        setDialogOpen(true);
    }

    function submit(event: FormEvent) {
        event.preventDefault();
        if (!editing && createStep === 1) {
            if (
                form.data.role &&
                form.data.name.trim() &&
                form.data.email.trim()
            )
                setCreateStep(2);
            return;
        }
        if (!confirmEdit || requiredMissing || form.processing) {
            return;
        }
        const options = {
            preserveScroll: true,
            onError: (errors: Record<string, string>) => {
                if (!editing && (errors.name || errors.email || errors.role))
                    setCreateStep(1);
            },
            onSuccess: (page: { props: Record<string, unknown> }) => {
                setDialogOpen(false);
                showAccountNotice(page.props.notice);
            },
        };
        form.transform(
            ({
                name,
                email,
                role: selectedRole,
                contact_no,
                nic,
                description,
                zone_id,
                address,
                licence_no,
                vehicle_number,
                vehicle_status,
            }) => ({
                name,
                email,
                ...(!editing
                    ? { role: selectedRole, confirmed: confirmEdit }
                    : {}),
                ...(showStaff ? { contact_no, nic, description } : {}),
                ...(showStaff && (worker || driver) ? { zone_id } : {}),
                ...(showStaff && worker ? { address } : {}),
                ...(showStaff && driver ? { licence_no } : {}),
                ...(!editing && driver
                    ? { vehicle_number, vehicle_status }
                    : {}),
            }),
        );
        if (editing) {
            form.put(AccountController.update.url(editing.user_id), options);
        } else {
            form.post(AccountController.store.url(), options);
        }
    }

    async function openLifecycle(account: Account) {
        if (readOnly) return;
        setDetailsId(null);
        setLifecycleAccount(account);
        setWarnings([]);
        setWarningsFailed(false);
        setWarningsLoading(true);
        lifecycleForm.setData({
            expected_status: account.account_status,
            target_status:
                account.account_status === 'active' ? 'deactivated' : 'active',
            reason: '',
            confirmed: false,
        });
        lifecycleForm.clearErrors();
        try {
            const response = await fetch(
                manager
                    ? StaffAccountController.responsibilities.url(
                          account.user_id,
                      )
                    : AccountLifecycleController.show.url(account.user_id),
                {
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                    cache: 'no-store',
                },
            );
            if (!response.ok) throw new Error('Responsibility lookup failed');
            const result: { warnings: string[] } = await response.json();
            setWarnings(result.warnings);
        } catch {
            setWarningsFailed(true);
        } finally {
            setWarningsLoading(false);
        }
    }

    function submitLifecycle(event: FormEvent) {
        event.preventDefault();
        if (readOnly) return;
        if (!lifecycleAccount) return;
        lifecycleForm.put(
            manager
                ? StaffAccountController.updateStatus.url(
                      lifecycleAccount.user_id,
                  )
                : AccountLifecycleController.update.url(
                      lifecycleAccount.user_id,
                  ),
            {
                preserveScroll: true,
                onSuccess: (page) => {
                    setLifecycleAccount(null);
                    showAccountNotice(page.props.notice);
                },
            },
        );
    }

    return (
        <>
            <Head title={title} />
            <div className="space-y-6 p-5 md:p-8">
                <header className="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <h1 className="text-2xl font-semibold tracking-tight text-brand-blue md:text-3xl">
                            {title}
                        </h1>
                        <p className="mt-1 text-sm text-muted-foreground">
                            {readOnly
                                ? 'View verified Workers and Delivery Staff in your current zone.'
                                : manager
                                  ? 'Review verified staff profiles and manage account access.'
                                  : 'Manage identity details and account invitations. Operational staff profiles are managed separately.'}
                        </p>
                    </div>
                    {admin && (
                        <Button onClick={openCreate}>
                            <Plus aria-hidden="true" /> Create user
                        </Button>
                    )}
                </header>
                <form
                    onSubmit={applyFilters}
                    className="space-y-4 rounded-xl border border-ash-200 bg-white p-4"
                >
                    <div className="flex flex-wrap items-end gap-3">
                        <div className="min-w-52 flex-1 space-y-1">
                            <Label htmlFor="account-search">
                                Search name or email
                            </Label>
                            <Input
                                id="account-search"
                                value={search}
                                onChange={(event) =>
                                    setSearch(event.target.value)
                                }
                                maxLength={160}
                                placeholder="Search accounts"
                                className="bg-white"
                            />
                        </div>
                        {!readOnly && (
                            <div className="min-w-36 space-y-1">
                                <Label htmlFor="status-filter">Status</Label>
                                <SearchOptions
                                    id="status-filter"
                                    value={status}
                                    onChange={setStatus}
                                    placeholder="All statuses"
                                    floating
                                    options={[
                                        { value: '', label: 'All statuses' },
                                        { value: 'active', label: 'Active' },
                                        {
                                            value: 'deactivated',
                                            label: 'Deactivated',
                                        },
                                        ...(!manager
                                            ? [
                                                  {
                                                      value: 'verified',
                                                      label: 'Verified',
                                                  },
                                                  {
                                                      value: 'not_verified',
                                                      label: 'Not verified',
                                                  },
                                              ]
                                            : []),
                                    ]}
                                />
                            </div>
                        )}
                        {!readOnly && (manager || zoneRoles.includes(role)) && (
                            <div className="min-w-44 space-y-1">
                                <Label htmlFor="zone-filter">Zone</Label>
                                <SearchOptions
                                    id="zone-filter"
                                    floating
                                    value={zone}
                                    options={[
                                        { value: '', label: 'All zones' },
                                        ...zones.map((item) => ({
                                            value: item.zone_id,
                                            label: item.zone_name,
                                        })),
                                    ]}
                                    placeholder="All zones"
                                    onChange={setZone}
                                />
                            </div>
                        )}
                        <Button
                            type="submit"
                            variant="outline"
                            disabled={loading}
                            className="border-brand-blue text-brand-blue hover:bg-brand-blue-light hover:text-brand-blue"
                        >
                            <Search aria-hidden="true" />{' '}
                            {loading ? 'Loading...' : 'Apply filters'}
                        </Button>
                        <Button
                            type="button"
                            variant="ghost"
                            disabled={
                                loading ||
                                (!search && !role && !status && !zone)
                            }
                            onClick={clearFilters}
                            className="text-brand-blue hover:bg-brand-blue-light hover:text-brand-blue"
                        >
                            Clear filters
                        </Button>
                    </div>
                    <div
                        role="group"
                        aria-label="Filter accounts by role"
                        className="flex flex-wrap gap-2 border-t border-ash-200 pt-4"
                    >
                        {[{ value: '', label: 'All' }, ...roles].map((item) => (
                            <button
                                key={item.value}
                                type="button"
                                aria-pressed={role === item.value}
                                disabled={loading}
                                onClick={() => selectRole(item.value)}
                                className={`min-h-9 rounded-md border px-4 text-sm font-medium transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-blue ${role === item.value ? 'border-brand-blue bg-brand-blue text-white' : 'border-ash-200 bg-white text-brand-blue hover:border-brand-blue hover:bg-brand-blue-light'}`}
                            >
                                {item.label}
                            </button>
                        ))}
                    </div>
                </form>

                <TooltipProvider delayDuration={150}>
                    <section
                        aria-label="Accounts"
                        className="grid items-start gap-4 md:grid-cols-2 2xl:grid-cols-3"
                    >
                        {accounts.data.map((account) => {
                            const locationReady =
                                account.latitude != null &&
                                account.longitude != null &&
                                Number.isFinite(Number(account.latitude)) &&
                                Number.isFinite(Number(account.longitude)) &&
                                Math.abs(Number(account.latitude)) <= 90 &&
                                Math.abs(Number(account.longitude)) <= 180;
                            const checks = [
                                {
                                    label: 'Email',
                                    done: Boolean(account.email_verified_at),
                                    reason: 'Email verification is pending.',
                                },
                                {
                                    label: 'Password',
                                    done: Boolean(account.password_set_at),
                                    reason: 'The user has not established their password.',
                                },
                                ...(photoRequired || account.role === 'admin'
                                    ? [
                                          {
                                              label: 'Photo',
                                              done: account.has_profile_photo,
                                              reason: 'A profile picture has not been uploaded.',
                                          },
                                      ]
                                    : []),
                                ...(account.role === 'outside_worker'
                                    ? [
                                          {
                                              label: 'Location',
                                              done: locationReady,
                                              reason: 'Valid latitude and longitude have not been saved.',
                                          },
                                      ]
                                    : []),
                            ];
                            const verified = checks.every(
                                (check) => check.done,
                            );
                            const fields = [
                                ['Employee code', account.employee_code],
                                ['Contact number', account.contact_no],
                                ['NIC', account.nic],
                                ['Description', account.description],
                                ...(admin && account.role === 'supervisor'
                                    ? [
                                          [
                                              'Assigned Zone',
                                              account.supervisor_zone_name ??
                                                  'Unassigned',
                                          ],
                                      ]
                                    : []),
                                [
                                    'Zone',
                                    account.worker_zone_name ||
                                        account.driver_zone_name,
                                ],
                                ['Address', account.address],
                                ['Driving licence', account.licence_no],
                                ['Vehicle', account.vehicle_number],
                                ...(account.role === 'outside_worker'
                                    ? [
                                          ['Latitude', account.latitude],
                                          ['Longitude', account.longitude],
                                      ]
                                    : []),
                            ];
                            const identity = (
                                <header className="flex gap-3">
                                    <Avatar className="size-14">
                                        <AvatarImage
                                            src={
                                                account.profile_pic ?? undefined
                                            }
                                            alt={account.name}
                                            className="object-cover"
                                        />
                                        <AvatarFallback className="bg-brand-blue-light font-semibold text-brand-blue">
                                            {account.name
                                                .trim()
                                                .slice(0, 1)
                                                .toUpperCase()}
                                        </AvatarFallback>
                                    </Avatar>
                                    <div className="min-w-0">
                                        <h2 className="font-semibold break-words">
                                            {account.name}
                                        </h2>
                                        <p className="text-sm break-all text-ash-600">
                                            {account.email}
                                        </p>
                                        <p className="mt-1 text-sm font-medium break-words text-brand-blue">
                                            {roles.find(
                                                (item) =>
                                                    item.value === account.role,
                                            )?.label ?? account.role}
                                            {admin &&
                                                account.role ===
                                                    'supervisor' && (
                                                    <span className="ml-2 inline-block rounded-md bg-brand-blue-light px-2 py-0.5 align-middle text-xs font-medium text-brand-blue">
                                                        {account.supervisor_zone_name ??
                                                            'Unassigned'}
                                                    </span>
                                                )}
                                        </p>
                                    </div>
                                </header>
                            );
                            const needsLinks =
                                admin &&
                                account.account_status === 'active' &&
                                (!account.email_verified_at ||
                                    !account.password_set_at);
                            const seeMore = (
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    className="ml-auto gap-2 text-brand-blue hover:bg-brand-blue-light"
                                    id={`account-details-${account.user_id}`}
                                    onClick={() =>
                                        setDetailsId(account.user_id)
                                    }
                                >
                                    See more{' '}
                                    <Expand
                                        aria-hidden="true"
                                        className="size-4"
                                    />
                                </Button>
                            );
                            const accountActions = (showDetails = true) =>
                                readOnly ? (
                                    showDetails ? (
                                        <div className="flex border-t border-ash-100 pt-3">
                                            {seeMore}
                                        </div>
                                    ) : null
                                ) : (
                                    <>
                                        <div className="flex flex-wrap gap-2 border-t border-ash-100 pt-3">
                                            {admin && (
                                                <Button
                                                    size="sm"
                                                    className="bg-brand-blue text-white hover:bg-brand-blue-hover"
                                                    onClick={() =>
                                                        openEdit(account)
                                                    }
                                                    aria-label={`Edit ${account.name}`}
                                                >
                                                    <Pencil
                                                        aria-hidden="true"
                                                        className="size-4"
                                                    />
                                                    Edit
                                                </Button>
                                            )}
                                            <button
                                                type="button"
                                                role="switch"
                                                aria-checked={
                                                    account.account_status ===
                                                    'active'
                                                }
                                                aria-label={
                                                    'Account active for ' +
                                                    account.name
                                                }
                                                onClick={() =>
                                                    void openLifecycle(account)
                                                }
                                                className="flex min-h-9 items-center gap-2 rounded-md px-2 text-sm focus-visible:outline-2 focus-visible:outline-brand-blue"
                                            >
                                                <span
                                                    className={
                                                        'flex h-6 w-11 items-center rounded-full p-0.5 transition-colors ' +
                                                        (account.account_status ===
                                                        'active'
                                                            ? 'bg-green-700'
                                                            : 'bg-brand-red')
                                                    }
                                                >
                                                    <span
                                                        className={
                                                            'size-5 rounded-full bg-white shadow transition-transform ' +
                                                            (account.account_status ===
                                                            'active'
                                                                ? 'translate-x-5'
                                                                : 'translate-x-0')
                                                        }
                                                    />
                                                </span>
                                                {account.account_status ===
                                                'active'
                                                    ? 'Active'
                                                    : 'Deactivated'}
                                            </button>
                                            {showDetails &&
                                                !needsLinks &&
                                                seeMore}
                                        </div>
                                        {admin &&
                                            account.account_status ===
                                                'active' &&
                                            (!account.email_verified_at ||
                                                !account.password_set_at) && (
                                                <div className="flex flex-wrap items-center gap-2 border-t border-ash-100 pt-3">
                                                    <p className="w-full text-xs text-ash-600">
                                                        {!account.password_set_at &&
                                                        !account.email_verified_at
                                                            ? 'Password setup pending. Email is verified when setup is completed.'
                                                            : !account.password_set_at
                                                              ? 'Password setup pending.'
                                                              : 'Email verification pending.'}
                                                    </p>
                                                    <Button
                                                        type="button"
                                                        variant="secondary"
                                                        size="sm"
                                                        disabled={
                                                            resending ===
                                                                account.user_id ||
                                                            Math.max(
                                                                account.setup_resend_available_at,
                                                                resendUntil[
                                                                    account
                                                                        .user_id
                                                                ] ?? 0,
                                                            ) > clock
                                                        }
                                                        onClick={() => {
                                                            setResending(
                                                                account.user_id,
                                                            );
                                                            router.post(
                                                                AccountController.resendSetup.url(
                                                                    account.user_id,
                                                                ),
                                                                {},
                                                                {
                                                                    preserveScroll: true,
                                                                    onSuccess: (
                                                                        page,
                                                                    ) => {
                                                                        setClock(
                                                                            Date.now() /
                                                                                1000,
                                                                        );
                                                                        setResendUntil(
                                                                            (
                                                                                previous,
                                                                            ) => ({
                                                                                ...previous,
                                                                                [account.user_id]:
                                                                                    Date.now() /
                                                                                        1000 +
                                                                                    180,
                                                                            }),
                                                                        );
                                                                        showAccountNotice(
                                                                            page
                                                                                .props
                                                                                .notice,
                                                                        );
                                                                    },
                                                                    onFinish:
                                                                        () =>
                                                                            setResending(
                                                                                null,
                                                                            ),
                                                                },
                                                            );
                                                        }}
                                                    >
                                                        {Math.max(
                                                            account.setup_resend_available_at,
                                                            resendUntil[
                                                                account.user_id
                                                            ] ?? 0,
                                                        ) > clock
                                                            ? 'Resend in ' +
                                                              Math.ceil(
                                                                  Math.max(
                                                                      account.setup_resend_available_at,
                                                                      resendUntil[
                                                                          account
                                                                              .user_id
                                                                      ] ?? 0,
                                                                  ) - clock,
                                                              ) +
                                                              's'
                                                            : resending ===
                                                                account.user_id
                                                              ? 'Sending...'
                                                              : 'Resend links'}
                                                    </Button>
                                                    {showDetails && seeMore}
                                                </div>
                                            )}
                                    </>
                                );
                            return (
                                <article
                                    key={account.user_id}
                                    className={
                                        'min-w-0 space-y-4 rounded-xl border p-5 transition-colors ' +
                                        (account.account_status === 'active'
                                            ? 'border-ash-200 bg-white'
                                            : 'border-brand-red/25 bg-gradient-to-br from-white to-brand-red-light opacity-70')
                                    }
                                >
                                    {identity}

                                    <div className="flex flex-wrap items-center gap-2">
                                        <span
                                            className={
                                                'inline-flex items-center rounded-md px-2.5 py-1 text-xs font-medium ' +
                                                (account.account_status ===
                                                'active'
                                                    ? 'bg-green-50 text-green-700'
                                                    : 'bg-brand-red-light text-brand-red')
                                            }
                                        >
                                            {account.account_status === 'active'
                                                ? 'Active'
                                                : 'Deactivated'}
                                        </span>
                                        {verified ? (
                                            <span className="inline-flex items-center gap-1 rounded-md bg-green-50 px-2.5 py-1 text-xs font-medium text-green-700">
                                                <Check
                                                    aria-hidden="true"
                                                    className="size-4"
                                                />
                                                Verified
                                            </span>
                                        ) : (
                                            <span className="inline-flex items-center rounded-md bg-brand-red-light px-2.5 py-1 text-xs font-medium text-brand-red">
                                                Not verified
                                            </span>
                                        )}
                                    </div>
                                    {!verified && (
                                        <div
                                            aria-label="Verification progress"
                                            className="flex flex-wrap gap-x-4 gap-y-2"
                                        >
                                            {checks.map((check) => (
                                                <Tooltip key={check.label}>
                                                    <TooltipTrigger asChild>
                                                        <button
                                                            type="button"
                                                            aria-label={
                                                                check.label +
                                                                (check.done
                                                                    ? ' complete'
                                                                    : ' pending')
                                                            }
                                                            className={
                                                                'flex items-center gap-1.5 rounded text-xs ' +
                                                                (check.done
                                                                    ? 'text-green-700'
                                                                    : 'text-brand-red')
                                                            }
                                                        >
                                                            {check.done ? (
                                                                <Check
                                                                    aria-hidden="true"
                                                                    className="size-4"
                                                                />
                                                            ) : (
                                                                <Circle
                                                                    aria-hidden="true"
                                                                    className="size-4"
                                                                />
                                                            )}
                                                            {check.label}
                                                        </button>
                                                    </TooltipTrigger>
                                                    <TooltipContent
                                                        hideArrow
                                                        className="bg-brand-blue-light text-brand-blue"
                                                    >
                                                        {check.done
                                                            ? check.label +
                                                              ' complete.'
                                                            : check.reason}
                                                    </TooltipContent>
                                                </Tooltip>
                                            ))}
                                        </div>
                                    )}

                                    {accountActions()}
                                    <Dialog
                                        open={detailsId === account.user_id}
                                        onOpenChange={(open) =>
                                            setDetailsId(
                                                open ? account.user_id : null,
                                            )
                                        }
                                    >
                                        <DialogContent className="application-shell max-h-[90dvh] grid-rows-[auto_minmax(0,1fr)] overflow-hidden rounded-2xl border-ash-200 bg-white p-6 text-soft-black shadow-xl sm:max-w-xl [&>button]:text-ash-500">
                                            <DialogHeader>
                                                <DialogTitle className="pr-8 text-xl text-brand-blue">
                                                    Account details
                                                </DialogTitle>
                                                <DialogDescription className="sr-only">
                                                    Profile, verification and
                                                    account actions
                                                </DialogDescription>
                                            </DialogHeader>
                                            <div className="account-dialog-scroll min-h-0 space-y-4 overflow-y-auto p-1">
                                                {identity}
                                                <dl className="mt-3 grid gap-3 text-sm">
                                                    <div>
                                                        <dt className="text-xs text-ash-500">
                                                            Security level
                                                        </dt>
                                                        <dd
                                                            className={
                                                                'mt-1 inline-flex items-center gap-1.5 rounded-md px-2.5 py-1 text-xs font-medium ' +
                                                                (account.two_factor_enabled
                                                                    ? 'bg-green-50 text-green-700'
                                                                    : 'bg-orange-50 text-orange-700')
                                                            }
                                                        >
                                                            {account.two_factor_enabled ? (
                                                                <ShieldCheck
                                                                    aria-hidden="true"
                                                                    className="size-4"
                                                                />
                                                            ) : (
                                                                <TriangleAlert
                                                                    aria-hidden="true"
                                                                    className="size-4"
                                                                />
                                                            )}
                                                            {account.two_factor_enabled
                                                                ? 'Good - 2FA enabled'
                                                                : 'Needs attention - 2FA off'}
                                                        </dd>
                                                    </div>
                                                    {fields
                                                        .filter(
                                                            ([, value]) =>
                                                                value != null &&
                                                                value !== '',
                                                        )
                                                        .map(
                                                            ([
                                                                label,
                                                                value,
                                                            ]) => (
                                                                <div
                                                                    key={String(
                                                                        label,
                                                                    )}
                                                                    className="min-w-0"
                                                                >
                                                                    <dt className="text-xs text-ash-500">
                                                                        {label}
                                                                    </dt>
                                                                    <dd className="break-words">
                                                                        {value}
                                                                        {label ===
                                                                            'Vehicle' &&
                                                                            account.vehicle_status && (
                                                                                <span
                                                                                    className={`ml-2 inline-flex rounded-md px-2 py-0.5 text-xs font-medium ${account.vehicle_status === 'available' ? 'bg-green-50 text-green-700' : 'bg-brand-red-light text-brand-red'}`}
                                                                                >
                                                                                    {account.vehicle_status ===
                                                                                    'available'
                                                                                        ? 'Available'
                                                                                        : 'Unavailable'}
                                                                                </span>
                                                                            )}
                                                                    </dd>
                                                                </div>
                                                            ),
                                                        )}
                                                    <div>
                                                        <dt className="text-xs text-ash-500">
                                                            Onboarding
                                                        </dt>
                                                        <dd>
                                                            {account.role ===
                                                            'admin'
                                                                ? 'Not required'
                                                                : account.profile_state ===
                                                                    'complete'
                                                                  ? 'Completed'
                                                                  : 'Pending'}
                                                        </dd>
                                                    </div>
                                                </dl>
                                                {accountActions(false)}
                                            </div>
                                        </DialogContent>
                                    </Dialog>
                                </article>
                            );
                        })}
                        {accounts.data.length === 0 && (
                            <p className="col-span-full py-10 text-center text-sm text-ash-500">
                                {emptyMessage ??
                                    'No accounts match these filters.'}
                            </p>
                        )}
                    </section>
                </TooltipProvider>
                <nav
                    aria-label="Account pages"
                    className="flex flex-wrap items-center justify-between gap-3 px-1 text-sm text-ash-500"
                >
                    <span>
                        {accounts.total} accounts | Page {accounts.current_page}{' '}
                        of {accounts.last_page}
                    </span>
                    <div className="flex gap-2">
                        <Button
                            variant="outline"
                            size="sm"
                            className="border-brand-blue text-brand-blue hover:bg-brand-blue-light hover:text-brand-blue"
                            disabled={!accounts.prev_page_url || loading}
                            onClick={() =>
                                accounts.prev_page_url &&
                                router.get(
                                    accounts.prev_page_url,
                                    {},
                                    { preserveState: true },
                                )
                            }
                        >
                            Previous
                        </Button>
                        <Button
                            variant="outline"
                            size="sm"
                            className="border-brand-blue text-brand-blue hover:bg-brand-blue-light hover:text-brand-blue"
                            disabled={!accounts.next_page_url || loading}
                            onClick={() =>
                                accounts.next_page_url &&
                                router.get(
                                    accounts.next_page_url,
                                    {},
                                    { preserveState: true },
                                )
                            }
                        >
                            Next
                        </Button>
                    </div>
                </nav>
            </div>
            {admin && (
                <Dialog open={dialogOpen} onOpenChange={setDialogOpen}>
                    <DialogContent className="application-shell max-h-[90dvh] grid-rows-[auto_minmax(0,1fr)] overflow-hidden rounded-2xl border border-ash-200 bg-white p-6 text-soft-black shadow-xl sm:max-w-2xl [&>button]:text-ash-500">
                        <DialogHeader>
                            <DialogTitle className="pr-8 text-xl font-semibold text-soft-black">
                                {editing ? 'Edit account' : 'Create user'}
                            </DialogTitle>
                            <DialogDescription className="sr-only">
                                {editing
                                    ? 'Edit account details'
                                    : `Step ${createStep} of 2`}
                            </DialogDescription>
                            {!editing && (
                                <ol
                                    aria-label="Registration progress"
                                    className="mt-3 flex items-center gap-3 text-sm"
                                >
                                    <li
                                        aria-current={
                                            createStep === 1
                                                ? 'step'
                                                : undefined
                                        }
                                        className="flex items-center gap-2 text-brand-blue"
                                    >
                                        <span className="grid size-7 place-items-center rounded-md bg-brand-blue text-white">
                                            1
                                        </span>
                                        User information
                                    </li>
                                    <li
                                        aria-hidden="true"
                                        className="h-px w-8 shrink-0 bg-ash-200"
                                    />
                                    <li
                                        aria-current={
                                            createStep === 2
                                                ? 'step'
                                                : undefined
                                        }
                                        className={`flex items-center gap-2 ${createStep === 2 ? 'text-brand-blue' : 'text-ash-500'}`}
                                    >
                                        <span
                                            className={`grid size-7 place-items-center rounded-md ${createStep === 2 ? 'bg-brand-blue text-white' : 'bg-ash-100 text-ash-500'}`}
                                        >
                                            2
                                        </span>
                                        Staff details
                                    </li>
                                </ol>
                            )}
                        </DialogHeader>
                        <div className="account-dialog-scroll min-h-0 overflow-y-auto overscroll-contain py-1 pr-2 pl-1">
                            <form onSubmit={submit} className="space-y-4">
                                {!editing && createStep === 1 && (
                                    <>
                                        <div className="space-y-1">
                                            <Label htmlFor="account-name">
                                                Full name
                                            </Label>
                                            <Input
                                                id="account-name"
                                                value={form.data.name}
                                                onChange={(event) =>
                                                    form.setData(
                                                        'name',
                                                        event.target.value,
                                                    )
                                                }
                                                maxLength={160}
                                                required
                                                autoComplete="name"
                                            />
                                            {form.errors.name && (
                                                <p
                                                    role="alert"
                                                    className="text-sm text-brand-red"
                                                >
                                                    {form.errors.name}
                                                </p>
                                            )}
                                        </div>
                                        <div className="space-y-1">
                                            <Label htmlFor="account-email">
                                                Email address
                                            </Label>
                                            <Input
                                                id="account-email"
                                                type="email"
                                                value={form.data.email}
                                                onChange={(event) =>
                                                    form.setData(
                                                        'email',
                                                        event.target.value,
                                                    )
                                                }
                                                maxLength={254}
                                                required
                                                autoComplete="email"
                                            />
                                            {form.errors.email && (
                                                <p
                                                    role="alert"
                                                    className="text-sm text-brand-red"
                                                >
                                                    {form.errors.email}
                                                </p>
                                            )}
                                        </div>
                                        <div className="grid items-start gap-3 sm:grid-cols-2">
                                            <div className="space-y-1">
                                                <Label htmlFor="account-role">
                                                    Role
                                                </Label>
                                                <SearchOptions
                                                    id="account-role"
                                                    placeholder="Select a staff role"
                                                    value={form.data.role}
                                                    options={roles.filter(
                                                        (item) =>
                                                            item.value !==
                                                            'admin',
                                                    )}
                                                    onChange={(value) => {
                                                        if (
                                                            value ===
                                                            form.data.role
                                                        )
                                                            return;
                                                        form.setData({
                                                            ...form.data,
                                                            zone_id: '',
                                                            address: '',
                                                            licence_no: '',
                                                            vehicle_number: '',
                                                            role: value,
                                                        });
                                                        form.clearErrors();
                                                        setConfirmEdit(false);
                                                    }}
                                                />
                                                {form.errors.role && (
                                                    <p
                                                        role="alert"
                                                        className="text-sm text-brand-red"
                                                    >
                                                        {form.errors.role}
                                                    </p>
                                                )}
                                            </div>
                                            {showStaff && (
                                                <div className="space-y-1">
                                                    <p className="text-sm text-ash-600">
                                                        Employee code
                                                    </p>
                                                    <p
                                                        id="staff-code"
                                                        className="py-2 text-sm font-medium text-brand-blue"
                                                    >
                                                        {roles.find(
                                                            (item) =>
                                                                item.value ===
                                                                form.data.role,
                                                        )
                                                            ?.employee_code_preview ??
                                                            ''}
                                                    </p>
                                                </div>
                                            )}
                                        </div>

                                        <div className="flex justify-end gap-2 pt-2">
                                            <Button
                                                type="button"
                                                variant="outline"
                                                onClick={() =>
                                                    setDialogOpen(false)
                                                }
                                            >
                                                Cancel
                                            </Button>
                                            <Button
                                                type="submit"
                                                disabled={
                                                    !form.data.role ||
                                                    !form.data.name.trim() ||
                                                    !form.data.email.trim()
                                                }
                                            >
                                                Next
                                            </Button>
                                        </div>
                                    </>
                                )}
                                {(editing || createStep === 2) && (
                                    <>
                                        <div className="grid gap-3 sm:grid-cols-2">
                                            <div className="space-y-1">
                                                <p className="text-sm text-ash-600">
                                                    Role
                                                </p>
                                                <p
                                                    id="details-role"
                                                    className="py-2 text-sm font-medium text-brand-blue"
                                                >
                                                    {roles.find(
                                                        (item) =>
                                                            item.value ===
                                                            form.data.role,
                                                    )?.label ?? ''}
                                                </p>
                                            </div>
                                            {showStaff && (
                                                <div className="space-y-1">
                                                    <p className="text-sm text-ash-600">
                                                        Employee code
                                                    </p>
                                                    <p
                                                        id="details-code"
                                                        className="py-2 text-sm font-medium text-brand-blue"
                                                    >
                                                        {editing?.employee_code ??
                                                            roles.find(
                                                                (item) =>
                                                                    item.value ===
                                                                    form.data
                                                                        .role,
                                                            )
                                                                ?.employee_code_preview ??
                                                            ''}
                                                    </p>
                                                </div>
                                            )}
                                        </div>
                                        {editing && (
                                            <>
                                                <div className="space-y-1">
                                                    <Label htmlFor="account-name">
                                                        Full name
                                                    </Label>
                                                    <Input
                                                        id="account-name"
                                                        value={form.data.name}
                                                        onChange={(event) =>
                                                            form.setData(
                                                                'name',
                                                                event.target
                                                                    .value,
                                                            )
                                                        }
                                                        maxLength={160}
                                                        required
                                                        autoComplete="name"
                                                    />
                                                    {form.errors.name && (
                                                        <p
                                                            role="alert"
                                                            className="text-sm text-brand-red"
                                                        >
                                                            {form.errors.name}
                                                        </p>
                                                    )}
                                                </div>
                                                <div className="space-y-1">
                                                    <Label htmlFor="account-email">
                                                        Email address
                                                    </Label>
                                                    <Input
                                                        id="account-email"
                                                        type="email"
                                                        value={form.data.email}
                                                        onChange={(event) =>
                                                            form.setData(
                                                                'email',
                                                                event.target
                                                                    .value,
                                                            )
                                                        }
                                                        maxLength={254}
                                                        required
                                                        autoComplete="email"
                                                    />
                                                    {form.errors.email && (
                                                        <p
                                                            role="alert"
                                                            className="text-sm text-brand-red"
                                                        >
                                                            {form.errors.email}
                                                        </p>
                                                    )}
                                                </div>
                                            </>
                                        )}
                                        {showStaff && (
                                            <div className="space-y-4">
                                                <div className="grid gap-3 sm:grid-cols-2">
                                                    {(
                                                        [
                                                            [
                                                                'contact_no',
                                                                'Contact number',
                                                            ],
                                                            ['nic', 'NIC'],
                                                        ] as const
                                                    ).map(([field, label]) => (
                                                        <div
                                                            key={field}
                                                            className="space-y-1"
                                                        >
                                                            <Label
                                                                htmlFor={field}
                                                            >
                                                                {label}
                                                            </Label>
                                                            <Input
                                                                id={field}
                                                                required={
                                                                    !editing
                                                                }
                                                                maxLength={40}
                                                                type={
                                                                    field ===
                                                                    'contact_no'
                                                                        ? 'tel'
                                                                        : 'text'
                                                                }
                                                                value={
                                                                    form.data[
                                                                        field
                                                                    ]
                                                                }
                                                                onChange={(
                                                                    event,
                                                                ) =>
                                                                    form.setData(
                                                                        field,
                                                                        event
                                                                            .target
                                                                            .value,
                                                                    )
                                                                }
                                                            />
                                                            {form.errors[
                                                                field
                                                            ] && (
                                                                <p
                                                                    role="alert"
                                                                    className="text-sm text-brand-red"
                                                                >
                                                                    {
                                                                        form
                                                                            .errors[
                                                                            field
                                                                        ]
                                                                    }
                                                                </p>
                                                            )}
                                                        </div>
                                                    ))}
                                                </div>
                                                <div className="space-y-1">
                                                    <Label htmlFor="description">
                                                        Description{' '}
                                                        <span className="font-normal text-ash-500">
                                                            (optional)
                                                        </span>
                                                    </Label>
                                                    <textarea
                                                        id="description"

                                                        rows={3}
                                                        maxLength={2000}
                                                        value={
                                                            form.data
                                                                .description
                                                        }
                                                        onChange={(event) =>
                                                            form.setData(
                                                                'description',
                                                                event.target
                                                                    .value,
                                                            )
                                                        }
                                                        className="w-full rounded-md border border-input bg-white px-3 py-2 text-sm"
                                                    />
                                                    {form.errors
                                                        .description && (
                                                        <p
                                                            role="alert"
                                                            className="text-sm text-brand-red"
                                                        >
                                                            {
                                                                form.errors
                                                                    .description
                                                            }
                                                        </p>
                                                    )}
                                                </div>
                                                {(worker || driver) && (
                                                    <div className="space-y-3 border-t pt-4">
                                                        <h3 className="font-semibold text-brand-blue">
                                                            {worker
                                                                ? 'Manufacturing profile'
                                                                : 'Driver profile'}
                                                        </h3>
                                                        <div className="grid items-start gap-3 sm:grid-cols-2">
                                                            <div className="space-y-1">
                                                                <Label htmlFor="staff-zone">
                                                                    Assigned
                                                                    zone
                                                                </Label>
                                                                <SearchOptions
                                                                    id="staff-zone"
                                                                    placeholder="Select a zone"
                                                                    value={
                                                                        form
                                                                            .data
                                                                            .zone_id
                                                                    }
                                                                    options={zones.map(
                                                                        (
                                                                            zone,
                                                                        ) => ({
                                                                            value: zone.zone_id,
                                                                            label: zone.zone_name,
                                                                        }),
                                                                    )}
                                                                    onChange={(
                                                                        value,
                                                                    ) =>
                                                                        form.setData(
                                                                            'zone_id',
                                                                            value,
                                                                        )
                                                                    }
                                                                />
                                                                <p className="text-sm text-brand-red">
                                                                    {
                                                                        form
                                                                            .errors
                                                                            .zone_id
                                                                    }
                                                                </p>
                                                            </div>
                                                            <div className="space-y-1">
                                                                <Label htmlFor="staff-role-detail">
                                                                    {worker
                                                                        ? 'Residential or manufacturing address'
                                                                        : 'Driving licence number'}
                                                                </Label>
                                                                <Input
                                                                    id="staff-role-detail"
                                                                    required={
                                                                        worker ||
                                                                        !editing
                                                                    }
                                                                    maxLength={
                                                                        worker
                                                                            ? 2000
                                                                            : 100
                                                                    }
                                                                    value={
                                                                        worker
                                                                            ? form
                                                                                  .data
                                                                                  .address
                                                                            : form
                                                                                  .data
                                                                                  .licence_no
                                                                    }
                                                                    onChange={(
                                                                        event,
                                                                    ) =>
                                                                        form.setData(
                                                                            worker
                                                                                ? 'address'
                                                                                : 'licence_no',
                                                                            event
                                                                                .target
                                                                                .value,
                                                                        )
                                                                    }
                                                                />
                                                                <p className="text-sm text-brand-red">
                                                                    {worker
                                                                        ? form
                                                                              .errors
                                                                              .address
                                                                        : form
                                                                              .errors
                                                                              .licence_no}
                                                                </p>
                                                            </div>
                                                        </div>
                                                    </div>
                                                )}
                                                {driver && (
                                                    <div className="space-y-3 border-t pt-4">
                                                        <h3 className="font-semibold text-brand-blue">
                                                            Vehicle information
                                                        </h3>
                                                        {editing ? (
                                                            <p className="text-sm text-ash-600">
                                                                {
                                                                    editing.vehicle_number
                                                                }
                                                            </p>
                                                        ) : (
                                                            <div className="grid gap-3 sm:grid-cols-2">
                                                                <div className="space-y-1">
                                                                    <Label htmlFor="staff-vehicle">
                                                                        Registration
                                                                        number
                                                                    </Label>
                                                                    <Input
                                                                        id="staff-vehicle"
                                                                        required
                                                                        maxLength={
                                                                            40
                                                                        }
                                                                        value={
                                                                            form
                                                                                .data
                                                                                .vehicle_number
                                                                        }
                                                                        onChange={(
                                                                            event,
                                                                        ) =>
                                                                            form.setData(
                                                                                'vehicle_number',
                                                                                event
                                                                                    .target
                                                                                    .value,
                                                                            )
                                                                        }
                                                                    />
                                                                    <p className="text-sm text-brand-red">
                                                                        {
                                                                            form
                                                                                .errors
                                                                                .vehicle_number
                                                                        }
                                                                    </p>
                                                                </div>
                                                            </div>
                                                        )}
                                                    </div>
                                                )}
                                            </div>
                                        )}
                                        <div className="flex items-center gap-3 rounded-md border border-ash-200 bg-ash-50 px-3 py-3">
                                            <Checkbox
                                                id="confirm-account-edit"
                                                checked={confirmEdit}
                                                onCheckedChange={(checked) =>
                                                    setConfirmEdit(
                                                        checked === true,
                                                    )
                                                }
                                                className="border-brand-blue data-[state=checked]:border-brand-blue data-[state=checked]:bg-brand-blue"
                                            />
                                            <Label
                                                htmlFor="confirm-account-edit"
                                                className="cursor-pointer text-sm font-normal text-soft-black"
                                            >
                                                {editing
                                                    ? 'I confirm these account changes'
                                                    : 'I confirm this account registration'}
                                            </Label>
                                        </div>
                                        <div className="flex justify-end gap-2 pt-2">
                                            {!editing && (
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    disabled={form.processing}
                                                    onClick={() => {
                                                        setCreateStep(1);
                                                        setConfirmEdit(false);
                                                    }}
                                                >
                                                    Back
                                                </Button>
                                            )}

                                            <Button
                                                type="button"
                                                variant="outline"
                                                className="border-brand-blue text-brand-blue hover:bg-brand-blue-light hover:text-brand-blue"
                                                onClick={() =>
                                                    setDialogOpen(false)
                                                }
                                            >
                                                Cancel
                                            </Button>
                                            <Button
                                                type="submit"
                                                disabled={
                                                    form.processing ||
                                                    !confirmEdit ||
                                                    requiredMissing
                                                }
                                                className="bg-brand-blue text-white hover:bg-brand-blue-hover dark:hover:bg-brand-blue-hover"
                                            >
                                                {form.processing
                                                    ? 'Saving...'
                                                    : editing
                                                      ? 'Save changes'
                                                      : 'Create account'}
                                            </Button>
                                        </div>
                                    </>
                                )}
                            </form>
                        </div>
                    </DialogContent>
                </Dialog>
            )}
            <Dialog
                open={lifecycleAccount !== null}
                onOpenChange={(open) => {
                    if (!open) setLifecycleAccount(null);
                }}
            >
                <DialogContent className="application-shell max-h-[90dvh] grid-rows-[auto_minmax(0,1fr)] overflow-hidden rounded-2xl border border-ash-200 bg-white p-6 text-soft-black shadow-xl sm:max-w-lg [&>button]:text-ash-500">
                    <DialogHeader>
                        <DialogTitle className="pr-8 text-xl font-semibold text-brand-blue">
                            {lifecycleAccount?.account_status === 'active'
                                ? 'Deactivate account'
                                : 'Activate account'}
                        </DialogTitle>
                        <DialogDescription className="text-sm break-all text-ash-500">
                            {lifecycleAccount?.name} - {lifecycleAccount?.email}
                        </DialogDescription>
                    </DialogHeader>
                    <div className="account-dialog-scroll min-h-0 overflow-y-auto overscroll-contain py-1 pr-2 pl-1">
                        <form onSubmit={submitLifecycle} className="space-y-4">
                            {(warningsLoading ||
                                warningsFailed ||
                                warnings.length > 0) && (
                                <div
                                    role="status"
                                    className="rounded-md bg-ash-50 p-3 text-sm text-ash-600"
                                >
                                    {warningsLoading ? (
                                        'Checking assignments...'
                                    ) : warningsFailed ? (
                                        'Unable to check assignments. Please retry.'
                                    ) : (
                                        <ul className="space-y-1">
                                            {warnings.map((warning) => (
                                                <li key={warning}>{warning}</li>
                                            ))}
                                        </ul>
                                    )}
                                </div>
                            )}
                            <div className="space-y-1">
                                <Label htmlFor="lifecycle-reason">Reason</Label>
                                <textarea
                                    id="lifecycle-reason"
                                    value={lifecycleForm.data.reason}
                                    onChange={(event) =>
                                        lifecycleForm.setData(
                                            'reason',
                                            event.target.value,
                                        )
                                    }
                                    minLength={10}
                                    maxLength={1000}
                                    required
                                    className="min-h-24 w-full rounded-md border border-ash-200 bg-white p-3 text-sm"
                                    placeholder="Explain the account status change"
                                />
                                {lifecycleForm.errors.reason && (
                                    <p
                                        role="alert"
                                        className="text-sm text-brand-red"
                                    >
                                        {lifecycleForm.errors.reason}
                                    </p>
                                )}
                            </div>
                            <div className="flex items-center gap-3 rounded-md border border-ash-200 bg-ash-50 p-3">
                                <Checkbox
                                    id="confirm-lifecycle"
                                    checked={lifecycleForm.data.confirmed}
                                    onCheckedChange={(checked) =>
                                        lifecycleForm.setData(
                                            'confirmed',
                                            checked === true,
                                        )
                                    }
                                    className="border-brand-blue data-[state=checked]:border-brand-blue data-[state=checked]:bg-brand-blue"
                                />
                                <Label
                                    htmlFor="confirm-lifecycle"
                                    className="cursor-pointer text-sm"
                                >
                                    I confirm this account status change
                                </Label>
                            </div>
                            {(lifecycleForm.errors.target_status ||
                                lifecycleForm.errors.confirmed) && (
                                <p
                                    role="alert"
                                    className="text-sm text-brand-red"
                                >
                                    {lifecycleForm.errors.target_status ||
                                        lifecycleForm.errors.confirmed}
                                </p>
                            )}
                            <div className="flex justify-end gap-2">
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={() => setLifecycleAccount(null)}
                                >
                                    Cancel
                                </Button>
                                <Button
                                    type="submit"
                                    disabled={
                                        lifecycleForm.processing ||
                                        warningsLoading ||
                                        warningsFailed ||
                                        (manager &&
                                            lifecycleAccount?.account_status ===
                                                'active' &&
                                            warnings.length > 0) ||
                                        !lifecycleForm.data.confirmed
                                    }
                                    className="bg-brand-blue text-white hover:bg-brand-blue-hover"
                                >
                                    {lifecycleForm.processing
                                        ? 'Saving...'
                                        : lifecycleAccount?.account_status ===
                                            'active'
                                          ? 'Deactivate account'
                                          : 'Activate account'}
                                </Button>
                            </div>
                        </form>
                    </div>
                </DialogContent>
            </Dialog>
        </>
    );
}
