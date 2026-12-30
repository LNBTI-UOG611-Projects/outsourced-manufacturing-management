import DirectoryPage from '@/components/application/directory-page';
import { Form, Head, Link, router, useForm } from '@inertiajs/react';
import { Expand, Package, Pencil, Plus, Search } from 'lucide-react';
import { useEffect, useRef, useState, type FormEvent } from 'react';
import SearchOptions from '@/components/accounts/search-options';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { cn } from '@/lib/utils';
import { formatValue, rateInMinorUnits } from '@/lib/weekly-stock-allocation';
import { index, store, update } from '@/routes/manager/net-types';
import { update as updateStatus } from '@/routes/manager/net-types/status';
import { netTypeStatuses, type NetTypeStatus } from './net-type-statuses';
import RateHistoryDialog from './rate-history-dialog';

type NetType = {
    net_type_id: string;
    type_name: string;
    unit_mfg_price: string;
    status: NetTypeStatus;
};

type Props = {
    search: string;
    status: NetTypeStatus | null;
    netTypes: {
        data: NetType[];
        current_page: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
};

const editorFieldClass =
    'h-12 rounded-lg border-ash-300 bg-white px-4 text-base text-soft-black shadow-none hover:border-ash-400 focus-visible:border-brand-blue focus-visible:ring-2 focus-visible:ring-brand-blue/15 aria-invalid:border-brand-red aria-invalid:ring-brand-red/20 md:text-base dark:aria-invalid:ring-brand-red/20';

export default function NetTypes({ search, status, netTypes }: Props) {
    const [editor, setEditor] = useState<NetType | 'create' | null>(null);
    const [draftRate, setDraftRate] = useState('');
    const [history, setHistory] = useState<NetType | null>(null);
    const [statusChange, setStatusChange] = useState<{
        netType: NetType;
        target: NetTypeStatus;
    } | null>(null);
    const [confirmedStatusChange, setConfirmedStatusChange] = useState(false);
    const statusForm = useForm<{ status: NetTypeStatus }>({
        status: 'inactive',
    });
    const [searchDraft, setSearchDraft] = useState(search);
    const [filterStatus, setFilterStatus] = useState<string>(status ?? '');
    const [filterLoading, setFilterLoading] = useState(false);
    const opener = useRef<HTMLButtonElement>(null);
    const addButton = useRef<HTMLButtonElement>(null);

    useEffect(() => {
        setSearchDraft(search);
        setFilterStatus(status ?? '');
    }, [search, status]);

    function editNetType(netType: NetType, button: HTMLButtonElement) {
        opener.current = button;
        setDraftRate(netType.unit_mfg_price);
        setEditor(netType);
    }

    function requestStatusChange(netType: NetType, target: NetTypeStatus) {
        statusForm.clearErrors();
        statusForm.setData('status', target);
        setConfirmedStatusChange(false);
        setStatusChange({ netType, target });
    }

    function saveStatusChange(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (!statusChange || !confirmedStatusChange || statusForm.processing)
            return;
        statusForm.patch(updateStatus.url(statusChange.netType.net_type_id), {
            preserveScroll: true,
            onSuccess: () => setStatusChange(null),
        });
    }

    function searchNetTypes(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();

        const data = new FormData(event.currentTarget);
        const entry = data.get('search');
        const value = typeof entry === 'string' ? entry.trim() : '';
        const filter = data.get('status');
        setFilterLoading(true);
        router.get(
            index.url(),
            {
                ...(value && { search: value }),
                ...(typeof filter === 'string' && filter && { status: filter }),
            },
            { onFinish: () => setFilterLoading(false) },
        );
    }

    const selected = editor === 'create' ? null : editor;
    const [whole, fraction = ''] = draftRate.trim().split('.');
    const priceChanged =
        selected !== null &&
        /^(?:\d+(?:\.\d{1,2})?|\.\d{1,2})$/.test(draftRate.trim()) &&
        BigInt(whole || '0') * 100n + BigInt(fraction.padEnd(2, '0')) !==
            rateInMinorUnits(selected.unit_mfg_price);

    return (
        <DirectoryPage>
            <Head title="Net Types" />

            <div className="flex flex-wrap items-start justify-between gap-4">
                <div>
                    <h1 className="text-2xl font-semibold tracking-tight text-brand-blue md:text-3xl">
                        Net Types
                    </h1>
                    <p className="mt-1 text-sm text-ash-600">
                        Manage manufacturing piece rates and availability for
                        future allocations.
                    </p>
                </div>
                <Button
                    ref={addButton}
                    type="button"
                    onClick={(event) => {
                        opener.current = event.currentTarget;
                        setDraftRate('');
                        setEditor('create');
                    }}
                >
                    <Plus aria-hidden="true" />
                    Create net type
                </Button>
            </div>

            <form
                key={JSON.stringify([search, status])}
                onSubmit={searchNetTypes}
                className="flex flex-wrap items-end gap-3 rounded-xl border border-ash-200 bg-white p-4"
            >
                <div className="grid min-w-48 flex-1 gap-2">
                    <Label htmlFor="net-type-search">Search by name</Label>
                    <Input
                        id="net-type-search"
                        type="search"
                        name="search"
                        value={searchDraft}
                        onChange={(event) => setSearchDraft(event.target.value)}
                        placeholder="Search by net type name"
                        maxLength={150}
                    />
                </div>
                <div className="grid min-w-40 gap-2">
                    <Label htmlFor="net-type-status-filter">Status</Label>
                    <SearchOptions
                        id="net-type-status-filter"
                        value={filterStatus}
                        options={[
                            { value: '', label: 'All statuses' },
                            ...Object.entries(netTypeStatuses).map(
                                ([value, item]) => ({
                                    value,
                                    label: item.label,
                                }),
                            ),
                        ]}
                        placeholder="All statuses"
                        onChange={setFilterStatus}
                        floating
                    />
                    <input type="hidden" name="status" value={filterStatus} />
                </div>
                <Button
                    type="submit"
                    variant="outline"
                    disabled={filterLoading}
                >
                    <Search aria-hidden="true" />
                    {filterLoading ? 'Loading...' : 'Apply filters'}
                </Button>
                <Button
                    type="button"
                    variant="ghost"
                    disabled={filterLoading}
                    onClick={() => {
                        setSearchDraft('');
                        setFilterStatus('');
                        setFilterLoading(true);
                        router.get(
                            index.url(),
                            {},
                            { onFinish: () => setFilterLoading(false) },
                        );
                    }}
                >
                    Clear filters
                </Button>
            </form>

            <section
                aria-label="Net types"
                className="application-results grid content-start items-start gap-4 px-1 pb-2 md:grid-cols-2 2xl:grid-cols-3"
            >
                {netTypes.data.map((netType) => (
                    <article
                        key={netType.net_type_id}
                        className={cn(
                            'min-w-0 space-y-4 rounded-xl border border-ash-200 p-5 transition-colors',
                            netType.status === 'discontinued'
                                ? 'bg-ash-50'
                                : 'bg-white',
                        )}
                    >
                        <header className="flex min-w-0 gap-3">
                            <span className="flex size-14 shrink-0 items-center justify-center rounded-full bg-brand-blue-light text-brand-blue">
                                <Package
                                    aria-hidden="true"
                                    className="size-6"
                                />
                            </span>
                            <div className="min-w-0 space-y-1">
                                <h2 className="font-semibold break-words">
                                    {netType.type_name}
                                </h2>
                                <Badge
                                    variant="outline"
                                    className={
                                        netTypeStatuses[netType.status].badge
                                    }
                                >
                                    {netTypeStatuses[netType.status].label}
                                </Badge>
                            </div>
                        </header>
                        <dl className="space-y-1">
                            <dt className="text-xs text-ash-600">
                                Unit manufacturing price
                            </dt>
                            <dd className="text-lg font-semibold text-brand-blue tabular-nums">
                                {formatValue(
                                    rateInMinorUnits(netType.unit_mfg_price),
                                )}
                            </dd>
                        </dl>
                        <div className="flex flex-wrap items-center gap-2 border-t border-ash-100 pt-3">
                            <Button
                                type="button"
                                size="sm"
                                className="bg-brand-blue text-white hover:bg-brand-blue-hover"
                                aria-label={'Edit ' + netType.type_name}
                                aria-haspopup="dialog"
                                onClick={(event) =>
                                    editNetType(netType, event.currentTarget)
                                }
                            >
                                <Pencil aria-hidden="true" className="size-4" />{' '}
                                Edit
                            </Button>
                            <button
                                type="button"
                                role="switch"
                                aria-checked={netType.status === 'active'}
                                aria-label={
                                    'Net type active for ' + netType.type_name
                                }
                                disabled={
                                    netType.status === 'discontinued' ||
                                    statusForm.processing
                                }
                                onClick={() =>
                                    requestStatusChange(
                                        netType,
                                        netType.status === 'active'
                                            ? 'inactive'
                                            : 'active',
                                    )
                                }
                                className="flex min-h-9 items-center gap-2 rounded-md px-2 text-sm focus-visible:outline-2 focus-visible:outline-brand-blue disabled:cursor-not-allowed disabled:opacity-60"
                            >
                                <span
                                    className={cn(
                                        'flex h-6 w-11 shrink-0 items-center rounded-full p-0.5 transition-colors',
                                        netType.status === 'active'
                                            ? 'bg-green-700'
                                            : netType.status === 'discontinued'
                                              ? 'bg-ash-300'
                                              : 'bg-brand-red',
                                    )}
                                >
                                    <span
                                        className={cn(
                                            'size-5 rounded-full bg-white shadow transition-transform',
                                            netType.status === 'active'
                                                ? 'translate-x-5'
                                                : 'translate-x-0',
                                        )}
                                    />
                                </span>
                                {netTypeStatuses[netType.status].label}
                            </button>
                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                className="ml-auto gap-2 text-brand-blue hover:bg-brand-blue-light"
                                aria-label={
                                    'Price history for ' + netType.type_name
                                }
                                aria-haspopup="dialog"
                                onClick={() => setHistory(netType)}
                            >
                                Price history{' '}
                                <Expand aria-hidden="true" className="size-4" />
                            </Button>
                            {netType.status !== 'discontinued' && (
                                <Button
                                    type="button"
                                    variant="destructive"
                                    size="sm"
                                    className="w-full"
                                    disabled={statusForm.processing}
                                    onClick={() =>
                                        requestStatusChange(
                                            netType,
                                            'discontinued',
                                        )
                                    }
                                >
                                    Permanently deactivate
                                </Button>
                            )}
                        </div>
                    </article>
                ))}
            </section>
            {netTypes.data.length === 0 && (
                <p className="rounded-xl border border-ash-200 bg-white p-6 text-ash-600">
                    {search || status
                        ? 'No net types match your filters.'
                        : 'No net types on this page.'}
                </p>
            )}

            {(netTypes.prev_page_url || netTypes.next_page_url) && (
                <nav
                    aria-label="Net type pages"
                    className="flex items-center justify-end gap-3"
                >
                    {netTypes.prev_page_url && (
                        <Button asChild variant="outline">
                            <Link href={netTypes.prev_page_url}>Previous</Link>
                        </Button>
                    )}
                    <span className="text-sm text-ash-600">
                        Page {netTypes.current_page}
                    </span>
                    {netTypes.next_page_url && (
                        <Button asChild variant="outline">
                            <Link href={netTypes.next_page_url}>Next</Link>
                        </Button>
                    )}
                </nav>
            )}

            <Dialog
                open={statusChange !== null}
                onOpenChange={(open) => {
                    if (!open && !statusForm.processing) setStatusChange(null);
                }}
            >
                {statusChange && (
                    <DialogContent
                        className="application-shell max-h-[90dvh] overflow-y-auto rounded-2xl border-ash-200 bg-white p-6 text-soft-black shadow-xl sm:max-w-lg [&>button]:text-ash-500"
                        onEscapeKeyDown={(event) => {
                            if (statusForm.processing) event.preventDefault();
                        }}
                    >
                        <DialogHeader>
                            <DialogTitle className="pr-8 text-xl font-semibold text-brand-blue">
                                {statusChange.target === 'discontinued'
                                    ? 'Permanently deactivate net type'
                                    : statusChange.target === 'inactive'
                                      ? 'Deactivate net type'
                                      : 'Reactivate net type'}
                            </DialogTitle>
                            <DialogDescription className="break-words text-ash-600">
                                {statusChange.netType.type_name}
                            </DialogDescription>
                        </DialogHeader>
                        <form onSubmit={saveStatusChange} className="space-y-4">
                            <p className="text-sm text-ash-600">
                                {statusChange.target === 'discontinued'
                                    ? 'This permanently discontinues the net type. It cannot be reactivated or used for new allocations.'
                                    : statusChange.target === 'inactive'
                                      ? 'This net type will be unavailable for new allocations until reactivated.'
                                      : 'This net type will become available for new allocations.'}{' '}
                                Existing allocations and their applied prices
                                remain unchanged.
                            </p>
                            <label className="flex items-start gap-2 text-sm">
                                <input
                                    type="checkbox"
                                    checked={confirmedStatusChange}
                                    onChange={(event) =>
                                        setConfirmedStatusChange(
                                            event.target.checked,
                                        )
                                    }
                                    required
                                    disabled={statusForm.processing}
                                    className="mt-0.5 size-4 shrink-0 accent-brand-blue"
                                />
                                {statusChange.target === 'discontinued'
                                    ? 'I understand this action is permanent and cannot be undone.'
                                    : 'I confirm this availability change.'}
                            </label>
                            <InputError
                                role="alert"
                                className="text-brand-red"
                                message={statusForm.errors.status}
                            />
                            <DialogFooter>
                                <Button
                                    type="button"
                                    variant="outline"
                                    disabled={statusForm.processing}
                                    onClick={() => setStatusChange(null)}
                                >
                                    Cancel
                                </Button>
                                <Button
                                    type="submit"
                                    variant={
                                        statusChange.target === 'active'
                                            ? 'default'
                                            : 'destructive'
                                    }
                                    disabled={
                                        !confirmedStatusChange ||
                                        statusForm.processing
                                    }
                                >
                                    {statusForm.processing
                                        ? 'Saving...'
                                        : statusChange.target === 'discontinued'
                                          ? 'Permanently deactivate'
                                          : statusChange.target === 'inactive'
                                            ? 'Deactivate'
                                            : 'Reactivate'}
                                </Button>
                            </DialogFooter>
                        </form>
                    </DialogContent>
                )}
            </Dialog>

            <Dialog
                open={editor !== null}
                onOpenChange={(open) => {
                    if (!open) setEditor(null);
                }}
            >
                {editor !== null && (
                    <DialogContent
                        className="application-shell max-h-[90dvh] overflow-y-auto rounded-2xl border-ash-200 bg-white p-6 text-soft-black shadow-xl sm:max-w-xl [&>button]:text-ash-500"
                        onCloseAutoFocus={(event) => {
                            event.preventDefault();
                            (opener.current?.isConnected
                                ? opener.current
                                : addButton.current
                            )?.focus();
                        }}
                    >
                        <DialogHeader>
                            <DialogTitle className="pr-10 text-xl font-semibold tracking-tight text-brand-blue">
                                {selected ? 'Edit net type' : 'Create net type'}
                            </DialogTitle>
                            <DialogDescription className="text-sm leading-relaxed text-ash-500">
                                The current manufacturing price applies to
                                future allocations.
                            </DialogDescription>
                        </DialogHeader>
                        <Form
                            action={
                                selected
                                    ? update(selected.net_type_id)
                                    : store()
                            }
                            onSuccess={() => setEditor(null)}
                            options={{ preserveScroll: true }}
                            className="space-y-5"
                        >
                            {({ errors, processing }) => (
                                <>
                                    <div className="grid gap-2">
                                        <Label
                                            htmlFor="net-type-name"
                                            className="text-ash-700"
                                        >
                                            Name
                                        </Label>
                                        <Input
                                            id="net-type-name"
                                            name="type_name"
                                            className={editorFieldClass}
                                            defaultValue={selected?.type_name}
                                            required
                                            maxLength={150}
                                            aria-invalid={!!errors.type_name}
                                            aria-describedby={
                                                errors.type_name
                                                    ? 'net-type-name-error'
                                                    : undefined
                                            }
                                        />
                                        <InputError
                                            id="net-type-name-error"
                                            role="alert"
                                            className="text-brand-red dark:text-brand-red"
                                            message={errors.type_name}
                                        />
                                    </div>
                                    <div className="grid gap-2">
                                        <Label
                                            htmlFor="net-type-price"
                                            className="text-ash-700"
                                        >
                                            Unit price (LKR)
                                        </Label>
                                        <Input
                                            id="net-type-price"
                                            name="unit_mfg_price"
                                            className={editorFieldClass}
                                            inputMode="decimal"
                                            value={draftRate}
                                            onChange={(event) =>
                                                setDraftRate(event.target.value)
                                            }
                                            required
                                            aria-invalid={
                                                !!errors.unit_mfg_price
                                            }
                                            aria-describedby={
                                                errors.unit_mfg_price
                                                    ? 'net-type-price-error'
                                                    : undefined
                                            }
                                        />
                                        <InputError
                                            id="net-type-price-error"
                                            role="alert"
                                            className="text-brand-red dark:text-brand-red"
                                            message={errors.unit_mfg_price}
                                        />
                                        {selected && (
                                            <input
                                                type="hidden"
                                                name="expected_unit_mfg_price"
                                                value={selected.unit_mfg_price}
                                            />
                                        )}
                                        <InputError
                                            role="alert"
                                            className="text-brand-red"
                                            message={
                                                errors.expected_unit_mfg_price
                                            }
                                        />
                                        {priceChanged && (
                                            <label
                                                key={draftRate}
                                                className="flex items-start gap-2 rounded-lg bg-brand-blue-light p-3 text-sm text-brand-blue"
                                            >
                                                <input
                                                    type="checkbox"
                                                    required
                                                    className="mt-0.5 size-4 shrink-0 accent-brand-blue"
                                                />
                                                Changing this manufacturing rate
                                                affects new StockItem
                                                allocations only. Previously
                                                allocated nets retain their
                                                original applied rates.
                                            </label>
                                        )}
                                    </div>
                                    <DialogFooter>
                                        <DialogClose asChild>
                                            <Button
                                                variant="outline"
                                                type="button"
                                                className="h-11 rounded-lg border-ash-300 bg-white text-ash-700 shadow-none hover:bg-ash-100"
                                            >
                                                Cancel
                                            </Button>
                                        </DialogClose>
                                        <Button
                                            type="submit"
                                            disabled={processing}
                                            className="h-11 rounded-lg bg-brand-blue text-white shadow-none hover:bg-brand-blue-hover dark:hover:bg-brand-blue-hover"
                                        >
                                            {selected
                                                ? 'Save changes'
                                                : 'Create net type'}
                                        </Button>
                                    </DialogFooter>
                                </>
                            )}
                        </Form>
                    </DialogContent>
                )}
            </Dialog>
            {history && (
                <RateHistoryDialog
                    key={history.net_type_id}
                    id={history.net_type_id}
                    name={history.type_name}
                    onClose={() => setHistory(null)}
                />
            )}
        </DirectoryPage>
    );
}
