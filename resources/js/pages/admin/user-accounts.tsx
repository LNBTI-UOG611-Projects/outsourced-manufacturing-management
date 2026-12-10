import { Head, router, useForm } from '@inertiajs/react';
import { Plus, Search } from 'lucide-react';
import { FormEvent, useEffect, useState } from 'react';
import { toast } from 'sonner';
import AccountController from '@/actions/App/Http/Controllers/Admin/AccountController';
import AccountLifecycleController from '@/actions/App/Http/Controllers/Admin/AccountLifecycleController';
import { Badge } from '@/components/ui/badge';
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
    staff_status: string | null;
    profile_state: 'not_required' | 'incomplete' | 'inactive' | 'complete';
    worker_zone_name: string | null;
    licence_no: string | null;
};
type PageData = {
    data: Account[];
    current_page: number;
    last_page: number;
    total: number;
    prev_page_url: string | null;
    next_page_url: string | null;
};
type Filters = { search: string; role: string; status: string };
type Role = { value: string; label: string };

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

export default function UserAccounts({
    accounts,
    filters,
    roles,
    notice,
}: {
    accounts: PageData;
    filters: Filters;
    roles: Role[];
    notice?: string;
}) {
    const [search, setSearch] = useState(filters.search);
    const [role, setRole] = useState(filters.role);
    const [status, setStatus] = useState(filters.status);
    const [editing, setEditing] = useState<Account | null>(null);
    const [dialogOpen, setDialogOpen] = useState(false);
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
    const form = useForm({ name: '', email: '', role: 'outside_worker' });

    useEffect(() => {
        showAccountNotice(notice);
    }, [notice]);

    useEffect(() => {
        setSearch(filters.search);
        setRole(filters.role);
        setStatus(filters.status);
    }, [filters.search, filters.role, filters.status]);

    function applyFilters(event?: FormEvent, selectedRole = role) {
        event?.preventDefault();
        setLoading(true);
        router.get(
            AccountController.index.url(),
            { search, role: selectedRole, status },
            {
                preserveState: true,
                replace: true,
                onFinish: () => setLoading(false),
            },
        );
    }

    function selectRole(selectedRole: string) {
        setRole(selectedRole);
        applyFilters(undefined, selectedRole);
    }

    function clearFilters() {
        setSearch('');
        setRole('');
        setStatus('');
        setLoading(true);
        router.get(
            AccountController.index.url(),
            {},
            {
                preserveState: true,
                replace: true,
                onFinish: () => setLoading(false),
            },
        );
    }

    function openCreate() {
        setEditing(null);
        setConfirmEdit(false);
        form.setData({ name: '', email: '', role: 'outside_worker' });
        form.clearErrors();
        setDialogOpen(true);
    }

    function openEdit(account: Account) {
        setEditing(account);
        setConfirmEdit(false);
        form.setData({
            name: account.name,
            email: account.email,
            role: account.role,
        });
        form.clearErrors();
        setDialogOpen(true);
    }

    function submit(event: FormEvent) {
        event.preventDefault();
        if (editing && !confirmEdit) {
            return;
        }
        const options = {
            preserveScroll: true,
            onSuccess: (page: { props: Record<string, unknown> }) => {
                setDialogOpen(false);
                showAccountNotice(page.props.notice);
            },
        };
        if (editing) {
            form.put(AccountController.update.url(editing.user_id), options);
        } else {
            form.post(AccountController.store.url(), options);
        }
    }

    async function openLifecycle(account: Account) {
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
                AccountLifecycleController.show.url(account.user_id),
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
        if (!lifecycleAccount) return;
        lifecycleForm.put(
            AccountLifecycleController.update.url(lifecycleAccount.user_id),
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
            <Head title="User Accounts" />
            <div className="space-y-6 p-5 md:p-8">
                <header className="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <h1 className="text-2xl font-semibold tracking-tight text-brand-blue md:text-3xl">
                            User Accounts
                        </h1>
                        <p className="mt-1 text-sm text-muted-foreground">
                            Manage identity details and account invitations.
                            Operational staff profiles are managed separately.
                        </p>
                    </div>
                    <Button onClick={openCreate}>
                        <Plus aria-hidden="true" /> Create account
                    </Button>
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
                        <div className="min-w-36 space-y-1">
                            <Label htmlFor="status-filter">Status</Label>
                            <select
                                id="status-filter"
                                value={status}
                                onChange={(event) =>
                                    setStatus(event.target.value)
                                }
                                className="h-9 w-full rounded-md border border-ash-200 bg-white px-3 text-sm"
                            >
                                <option value="">All statuses</option>
                                <option value="active">Active</option>
                                <option value="deactivated">Deactivated</option>
                            </select>
                        </div>
                        <Button
                            type="submit"
                            variant="outline"
                            disabled={loading}
                            className="border-brand-blue text-brand-blue hover:bg-brand-blue-light hover:text-brand-blue"
                        >
                            <Search aria-hidden="true" />{' '}
                            {loading ? 'Loading…' : 'Apply filters'}
                        </Button>
                        <Button
                            type="button"
                            variant="ghost"
                            disabled={loading || (!search && !role && !status)}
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
                <section
                    aria-label="Accounts"
                    className="overflow-hidden rounded-xl border border-border bg-background"
                >
                    <div className="overflow-x-auto">
                        <table className="w-full min-w-[900px] text-left text-sm">
                            <thead className="bg-brand-blue text-white">
                                <tr>
                                    <th
                                        scope="col"
                                        className="px-4 py-3 font-medium"
                                    >
                                        Name
                                    </th>
                                    <th
                                        scope="col"
                                        className="px-4 py-3 text-center font-medium"
                                    >
                                        Email
                                    </th>
                                    <th
                                        scope="col"
                                        className="px-4 py-3 text-center font-medium"
                                    >
                                        Role
                                    </th>
                                    <th
                                        scope="col"
                                        className="px-4 py-3 text-center font-medium"
                                    >
                                        Status
                                    </th>
                                    <th
                                        scope="col"
                                        className="px-4 py-3 text-center font-medium"
                                    >
                                        Verification
                                    </th>
                                    <th
                                        scope="col"
                                        className="px-4 py-3 text-center font-medium"
                                    >
                                        Staff profile
                                    </th>
                                    <th
                                        scope="col"
                                        className="px-4 py-3 text-center font-medium"
                                    >
                                        Actions
                                    </th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-border">
                                {accounts.data.map((account) => (
                                    <tr key={account.user_id}>
                                        <td className="px-4 py-3 font-medium">
                                            {account.name}
                                        </td>
                                        <td className="px-4 py-3 text-center text-muted-foreground">
                                            {account.email}
                                        </td>
                                        <td className="px-4 py-3 text-center">
                                            {roles.find(
                                                (item) =>
                                                    item.value === account.role,
                                            )?.label ?? account.role}
                                        </td>
                                        <td className="px-4 py-3 text-center">
                                            <Badge
                                                className={
                                                    account.account_status ===
                                                    'active'
                                                        ? 'bg-brand-blue-light text-brand-blue'
                                                        : 'bg-brand-red-light text-brand-red'
                                                }
                                            >
                                                {account.account_status ===
                                                'active'
                                                    ? 'Active'
                                                    : 'Deactivated'}
                                            </Badge>
                                        </td>
                                        <td className="px-4 py-3 text-center">
                                            {account.email_verified_at
                                                ? 'Verified'
                                                : 'Unverified'}
                                        </td>
                                        <td className="px-4 py-3 text-center">
                                            <div className="flex flex-col items-center gap-1">
                                                <Badge
                                                    variant="outline"
                                                    className={
                                                        account.profile_state ===
                                                        'complete'
                                                            ? 'border-brand-blue text-brand-blue'
                                                            : account.profile_state ===
                                                                'inactive'
                                                              ? 'border-brand-red text-brand-red'
                                                              : 'border-ash-300 text-ash-600'
                                                    }
                                                >
                                                    {account.profile_state ===
                                                    'not_required'
                                                        ? 'Not required'
                                                        : account.profile_state ===
                                                            'complete'
                                                          ? 'Profile recorded'
                                                          : account.profile_state ===
                                                              'inactive'
                                                            ? 'Staff inactive'
                                                            : 'Incomplete'}
                                                </Badge>
                                                {account.employee_code && (
                                                    <span className="text-xs text-ash-500">
                                                        {account.employee_code}
                                                    </span>
                                                )}
                                                {account.contact_no && (
                                                    <span className="text-xs text-ash-500">
                                                        {account.contact_no}
                                                    </span>
                                                )}
                                                {account.worker_zone_name && (
                                                    <span className="text-xs text-ash-500">
                                                        {
                                                            account.worker_zone_name
                                                        }
                                                    </span>
                                                )}
                                                {account.licence_no && (
                                                    <span className="text-xs text-ash-500">
                                                        Licence:{' '}
                                                        {account.licence_no}
                                                    </span>
                                                )}
                                            </div>
                                        </td>
                                        <td className="px-4 py-3">
                                            <div className="flex flex-col items-center gap-1">
                                                <Button
                                                    variant="destructive"
                                                    size="sm"
                                                    className="w-20 bg-brand-red text-white hover:bg-brand-red-hover hover:text-white dark:hover:bg-brand-red-hover"
                                                    onClick={() =>
                                                        openEdit(account)
                                                    }
                                                    aria-label={`Edit ${account.name}`}
                                                >
                                                    Edit
                                                </Button>
                                                <Button
                                                    variant="secondary"
                                                    size="sm"
                                                    className="min-w-20 bg-brand-blue-light text-brand-blue hover:bg-brand-blue-light/75 hover:text-brand-blue"
                                                    onClick={() =>
                                                        void openLifecycle(
                                                            account,
                                                        )
                                                    }
                                                    aria-label={`${account.account_status === 'active' ? 'Deactivate' : 'Activate'} ${account.name}`}
                                                >
                                                    {account.account_status ===
                                                    'active'
                                                        ? 'Deactivate'
                                                        : 'Activate'}
                                                </Button>
                                                {account.account_status ===
                                                    'active' &&
                                                    !account.email_verified_at && (
                                                        <Button
                                                            variant="secondary"
                                                            size="sm"
                                                            className="w-20 bg-brand-blue-light text-brand-blue hover:bg-brand-blue-light/75 hover:text-brand-blue"
                                                            onClick={() =>
                                                                router.post(
                                                                    AccountController.resendSetup.url(
                                                                        account.user_id,
                                                                    ),
                                                                    {},
                                                                    {
                                                                        preserveScroll: true,
                                                                        onSuccess:
                                                                            (
                                                                                page,
                                                                            ) =>
                                                                                showAccountNotice(
                                                                                    page
                                                                                        .props
                                                                                        .notice,
                                                                                ),
                                                                    },
                                                                )
                                                            }
                                                            aria-label={`Resend setup to ${account.name}`}
                                                        >
                                                            Resend
                                                        </Button>
                                                    )}
                                            </div>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                    {accounts.data.length === 0 && (
                        <p className="px-4 py-10 text-center text-sm text-muted-foreground">
                            No accounts match these filters.
                        </p>
                    )}
                </section>
                <nav
                    aria-label="Account pages"
                    className="flex flex-wrap items-center justify-between gap-3 px-1 text-sm text-ash-500"
                >
                    <span>
                        {accounts.total} accounts · Page {accounts.current_page}{' '}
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
            <Dialog open={dialogOpen} onOpenChange={setDialogOpen}>
                <DialogContent className="application-shell max-h-[90dvh] overflow-y-auto rounded-2xl border border-ash-200 bg-white p-6 text-soft-black shadow-xl sm:max-w-lg [&>button]:text-ash-500">
                    <DialogHeader>
                        <DialogTitle className="pr-8 text-xl font-semibold text-soft-black">
                            {editing ? 'Edit account' : 'Create account'}
                        </DialogTitle>
                        <DialogDescription className="text-sm text-ash-500">
                            {editing
                                ? 'Update identity details. Roles and credentials stay under their existing controls.'
                                : 'An initial password setup link and email verification link will be sent to the new user.'}
                        </DialogDescription>
                    </DialogHeader>
                    <form onSubmit={submit} className="space-y-4">
                        <div className="space-y-1">
                            <Label htmlFor="account-name">Name</Label>
                            <Input
                                id="account-name"
                                value={form.data.name}
                                onChange={(event) =>
                                    form.setData('name', event.target.value)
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
                            <Label htmlFor="account-email">Email</Label>
                            <Input
                                id="account-email"
                                type="email"
                                value={form.data.email}
                                onChange={(event) =>
                                    form.setData('email', event.target.value)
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
                        <div className="space-y-1">
                            <Label htmlFor="account-role">Role</Label>
                            {editing ? (
                                <p
                                    id="account-role"
                                    className="rounded-md border border-border bg-muted px-3 py-2 text-sm"
                                >
                                    {
                                        roles.find(
                                            (item) =>
                                                item.value === editing.role,
                                        )?.label
                                    }
                                </p>
                            ) : (
                                <select
                                    id="account-role"
                                    value={form.data.role}
                                    onChange={(event) =>
                                        form.setData('role', event.target.value)
                                    }
                                    className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                >
                                    {roles.map((item) => (
                                        <option
                                            key={item.value}
                                            value={item.value}
                                        >
                                            {item.label}
                                        </option>
                                    ))}
                                </select>
                            )}
                            {form.errors.role && (
                                <p
                                    role="alert"
                                    className="text-sm text-brand-red"
                                >
                                    {form.errors.role}
                                </p>
                            )}
                        </div>
                        {editing && (
                            <div className="flex items-center gap-3 rounded-md border border-ash-200 bg-ash-50 px-3 py-3">
                                <Checkbox
                                    id="confirm-account-edit"
                                    checked={confirmEdit}
                                    onCheckedChange={(checked) =>
                                        setConfirmEdit(checked === true)
                                    }
                                    className="border-brand-blue data-[state=checked]:border-brand-blue data-[state=checked]:bg-brand-blue"
                                />
                                <Label
                                    htmlFor="confirm-account-edit"
                                    className="cursor-pointer text-sm font-normal text-soft-black"
                                >
                                    I confirm these account changes
                                </Label>
                            </div>
                        )}
                        <div className="flex justify-end gap-2 pt-2">
                            <Button
                                type="button"
                                variant="outline"
                                className="border-brand-blue text-brand-blue hover:bg-brand-blue-light hover:text-brand-blue"
                                onClick={() => setDialogOpen(false)}
                            >
                                Cancel
                            </Button>
                            <Button
                                type="submit"
                                disabled={
                                    form.processing ||
                                    (Boolean(editing) && !confirmEdit)
                                }
                                className="bg-brand-blue text-white hover:bg-brand-blue-hover dark:hover:bg-brand-blue-hover"
                            >
                                {form.processing
                                    ? 'Saving…'
                                    : editing
                                      ? 'Save changes'
                                      : 'Create account'}
                            </Button>
                        </div>
                    </form>
                </DialogContent>
            </Dialog>
            <Dialog
                open={lifecycleAccount !== null}
                onOpenChange={(open) => {
                    if (!open) setLifecycleAccount(null);
                }}
            >
                <DialogContent className="application-shell max-h-[90dvh] overflow-y-auto rounded-2xl border border-ash-200 bg-white p-6 text-soft-black shadow-xl sm:max-w-lg [&>button]:text-ash-500">
                    <DialogHeader>
                        <DialogTitle className="pr-8 text-xl font-semibold text-brand-blue">
                            {lifecycleAccount?.account_status === 'active'
                                ? 'Deactivate account'
                                : 'Activate account'}
                        </DialogTitle>
                        <DialogDescription className="text-sm text-ash-500">
                            {lifecycleAccount?.name} · {lifecycleAccount?.email}
                        </DialogDescription>
                    </DialogHeader>
                    <form onSubmit={submitLifecycle} className="space-y-4">
                        {lifecycleAccount?.account_status === 'active' && (
                            <p className="text-sm text-ash-600">
                                Deactivation blocks sign-in and revokes existing
                                sessions on their next request. It does not
                                cancel work or change staff status.
                            </p>
                        )}
                        {lifecycleAccount?.account_status === 'deactivated' && (
                            <p className="text-sm text-ash-600">
                                Activation restores sign-in access only. Staff
                                profile status and operational assignments
                                remain unchanged.
                            </p>
                        )}
                        <div
                            className="rounded-md border border-ash-200 bg-ash-50 p-3 text-sm text-ash-600"
                            role="status"
                        >
                            {warningsLoading ? (
                                'Checking operational responsibilities…'
                            ) : warningsFailed ? (
                                'Responsibility check unavailable. Review operational assignments with authorized staff before proceeding.'
                            ) : warnings.length ? (
                                <ul className="list-disc space-y-1 pl-5">
                                    {warnings.map((warning) => (
                                        <li key={warning}>{warning}</li>
                                    ))}
                                </ul>
                            ) : (
                                'No scheduled or active assignments were found in the supported checks. Other custody or operational work may require separate review.'
                            )}
                        </div>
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
                            <p role="alert" className="text-sm text-brand-red">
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
                                    !lifecycleForm.data.confirmed
                                }
                                className="bg-brand-blue text-white hover:bg-brand-blue-hover"
                            >
                                {lifecycleForm.processing
                                    ? 'Saving…'
                                    : lifecycleAccount?.account_status ===
                                        'active'
                                      ? 'Deactivate account'
                                      : 'Activate account'}
                            </Button>
                        </div>
                    </form>
                </DialogContent>
            </Dialog>
        </>
    );
}
