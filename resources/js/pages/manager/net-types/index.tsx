import { Form, Head, Link, router } from '@inertiajs/react';
import { Check, ChevronDown, Plus, Search } from 'lucide-react';
import { useRef, useState, type FormEvent } from 'react';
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

const netTypeStatusValues = Object.keys(netTypeStatuses) as NetTypeStatus[];

const editorFieldClass =
    'h-12 rounded-lg border-ash-300 bg-white px-4 text-base text-soft-black shadow-none hover:border-ash-400 focus-visible:border-brand-blue focus-visible:ring-2 focus-visible:ring-brand-blue/15 aria-invalid:border-brand-red aria-invalid:ring-brand-red/20 md:text-base dark:aria-invalid:ring-brand-red/20';

export default function NetTypes({ search, status, netTypes }: Props) {
    const [editor, setEditor] = useState<NetType | 'create' | null>(null);
    const [draftStatus, setDraftStatus] = useState<NetTypeStatus>('active');
    const [draftRate, setDraftRate] = useState('');
    const [history, setHistory] = useState<NetType | null>(null);
    const [statusOpen, setStatusOpen] = useState(false);
    const statusTrigger = useRef<HTMLButtonElement>(null);
    const opener = useRef<HTMLButtonElement>(null);
    const addButton = useRef<HTMLButtonElement>(null);

    function closeStatusOptions() {
        setStatusOpen(false);
        statusTrigger.current?.focus();
    }

    function searchNetTypes(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();

        const data = new FormData(event.currentTarget);
        const entry = data.get('search');
        const value = typeof entry === 'string' ? entry.trim() : '';
        const filter = data.get('status');
        router.get(index.url(), {
            ...(value && { search: value }),
            ...(typeof filter === 'string' && filter && { status: filter }),
        });
    }

    const selected = editor === 'create' ? null : editor;
    const statusChanged = selected !== null && draftStatus !== selected.status;
    const [whole, fraction = ''] = draftRate.trim().split('.');
    const priceChanged =
        selected !== null &&
        /^(?:\d+(?:\.\d{1,2})?|\.\d{1,2})$/.test(draftRate.trim()) &&
        BigInt(whole || '0') * 100n + BigInt(fraction.padEnd(2, '0')) !==
            rateInMinorUnits(selected.unit_mfg_price);

    return (
        <div className="mx-auto max-w-5xl space-y-6">
            <Head title="Net Types" />

            <div className="flex items-center justify-between gap-4">
                <h1 className="text-2xl font-bold tracking-tight text-brand-blue sm:text-3xl">
                    Net Types
                </h1>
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
                    Add net type
                </Button>
            </div>

            <form
                key={JSON.stringify([search, status])}
                onSubmit={searchNetTypes}
                className="flex flex-wrap items-end gap-3"
            >
                <div className="grid w-full max-w-sm gap-2">
                    <Label htmlFor="net-type-search">Search by name</Label>
                    <Input
                        id="net-type-search"
                        type="search"
                        name="search"
                        defaultValue={search}
                        maxLength={150}
                    />
                </div>
                <div className="grid gap-2">
                    <Label htmlFor="net-type-status-filter">Status</Label>
                    <select
                        id="net-type-status-filter"
                        name="status"
                        defaultValue={status ?? ''}
                        className="h-9 rounded-md border border-input bg-card px-3 text-sm text-card-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                    >
                        <option value="">All</option>
                        {Object.entries(netTypeStatuses).map(
                            ([value, item]) => (
                                <option key={value} value={value}>
                                    {item.label}
                                </option>
                            ),
                        )}
                    </select>
                </div>
                <Button type="submit" variant="outline">
                    <Search aria-hidden="true" />
                    Apply filters
                </Button>
                {(search || status) && (
                    <Button asChild variant="ghost">
                        <Link href={index()}>Clear filters</Link>
                    </Button>
                )}
            </form>

            <div className="overflow-hidden rounded-lg border bg-card text-card-foreground">
                <table className="w-full table-fixed text-center text-sm">
                    <caption className="sr-only">
                        Net types, current manufacturing prices, and status
                    </caption>
                    <thead className="bg-brand-blue text-sm text-white">
                        <tr>
                            <th
                                scope="col"
                                className="px-4 py-3 text-left font-semibold"
                            >
                                Name
                            </th>
                            <th
                                scope="col"
                                className="w-40 px-4 py-3 font-semibold"
                            >
                                Unit price
                            </th>
                            <th
                                scope="col"
                                className="w-32 px-4 py-3 font-semibold"
                            >
                                Status
                            </th>
                            <th
                                scope="col"
                                className="w-28 px-4 py-3 font-semibold"
                            >
                                Actions
                            </th>
                        </tr>
                    </thead>
                    <tbody className="divide-y">
                        {netTypes.data.map((netType) => (
                            <tr key={netType.net_type_id}>
                                <td className="px-4 py-3 text-left break-words">
                                    {netType.type_name}
                                </td>
                                <td className="px-4 py-3 tabular-nums">
                                    {formatValue(
                                        rateInMinorUnits(
                                            netType.unit_mfg_price,
                                        ),
                                    )}
                                </td>
                                <td className="px-4 py-3">
                                    <Badge
                                        variant="outline"
                                        className={
                                            netTypeStatuses[netType.status]
                                                .badge
                                        }
                                    >
                                        {netTypeStatuses[netType.status].label}
                                    </Badge>
                                </td>
                                <td className="px-4 py-3">
                                    <div className="flex flex-wrap justify-center gap-2">
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            aria-haspopup="dialog"
                                            onClick={() => setHistory(netType)}
                                        >
                                            Rate history
                                        </Button>
                                        <Button
                                            type="button"
                                            variant="destructive"
                                            size="sm"
                                            className="bg-brand-red text-white hover:bg-brand-red-hover dark:bg-brand-red dark:hover:bg-brand-red-hover"
                                            aria-label={`Edit ${netType.type_name}`}
                                            aria-haspopup="dialog"
                                            onClick={(event) => {
                                                opener.current =
                                                    event.currentTarget;
                                                setDraftStatus(netType.status);
                                                setDraftRate(
                                                    netType.unit_mfg_price,
                                                );
                                                setStatusOpen(false);
                                                setEditor(netType);
                                            }}
                                        >
                                            Edit
                                        </Button>
                                    </div>
                                </td>
                            </tr>
                        ))}
                        {netTypes.data.length === 0 && (
                            <tr>
                                <td
                                    colSpan={4}
                                    className="px-4 py-8 text-center text-muted-foreground"
                                >
                                    {search || status
                                        ? 'No net types match your filters.'
                                        : 'No net types on this page.'}
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>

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
                    <span className="text-sm text-muted-foreground">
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
                open={editor !== null}
                onOpenChange={(open) => {
                    if (!open) setEditor(null);
                }}
            >
                {editor !== null && (
                    <DialogContent
                        className="application-shell max-h-[90dvh] overflow-y-auto rounded-2xl border-0 bg-white p-6 text-soft-black shadow-2xl shadow-brand-blue/25 sm:max-w-md [&>button]:flex [&>button]:size-11 [&>button]:items-center [&>button]:justify-center [&>button]:text-ash-500"
                        overlayClassName="bg-brand-blue/45 backdrop-blur-sm"
                        onEscapeKeyDown={(event) => {
                            if (statusOpen) {
                                event.preventDefault();
                                closeStatusOptions();
                            }
                        }}
                        onCloseAutoFocus={(event) => {
                            event.preventDefault();
                            (opener.current?.isConnected
                                ? opener.current
                                : addButton.current
                            )?.focus();
                        }}
                    >
                        <DialogHeader>
                            <DialogTitle className="pr-10 text-xl font-semibold tracking-tight">
                                {selected ? 'Edit net type' : 'Add net type'}
                            </DialogTitle>
                            <DialogDescription className="text-sm leading-relaxed text-ash-500">
                                The current price and status apply to future
                                allocations.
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
                                    {selected && (
                                        <div className="grid gap-2">
                                            <Label
                                                htmlFor="net-type-status"
                                                className="text-ash-700"
                                            >
                                                Status
                                            </Label>
                                            <Button
                                                id="net-type-status"
                                                ref={statusTrigger}
                                                type="button"
                                                variant="outline"
                                                className={cn(
                                                    editorFieldClass,
                                                    'w-full justify-between font-normal',
                                                )}
                                                disabled={
                                                    selected.status ===
                                                    'discontinued'
                                                }
                                                aria-expanded={statusOpen}
                                                aria-controls="net-type-status-options"
                                                aria-invalid={!!errors.status}
                                                aria-describedby={
                                                    errors.status
                                                        ? 'net-type-status-error'
                                                        : undefined
                                                }
                                                onClick={() =>
                                                    setStatusOpen(
                                                        (open) => !open,
                                                    )
                                                }
                                            >
                                                {
                                                    netTypeStatuses[draftStatus]
                                                        .label
                                                }
                                                <ChevronDown
                                                    aria-hidden="true"
                                                    className={cn(
                                                        'text-ash-500',
                                                        statusOpen &&
                                                            'rotate-180',
                                                    )}
                                                />
                                            </Button>
                                            <div
                                                id="net-type-status-options"
                                                role="group"
                                                aria-label="Status options"
                                                hidden={!statusOpen}
                                            >
                                                <div className="grid gap-1 rounded-lg border border-ash-200 bg-white p-1">
                                                    {netTypeStatusValues.map(
                                                        (value) => (
                                                            <Button
                                                                key={value}
                                                                type="button"
                                                                variant="ghost"
                                                                className={cn(
                                                                    'justify-start text-soft-black',
                                                                    value ===
                                                                        draftStatus &&
                                                                        'bg-brand-blue-light text-brand-blue',
                                                                )}
                                                                aria-pressed={
                                                                    value ===
                                                                    draftStatus
                                                                }
                                                                onClick={() => {
                                                                    setDraftStatus(
                                                                        value,
                                                                    );
                                                                    closeStatusOptions();
                                                                }}
                                                            >
                                                                {
                                                                    netTypeStatuses[
                                                                        value
                                                                    ].label
                                                                }
                                                                {value ===
                                                                    draftStatus && (
                                                                    <Check
                                                                        aria-hidden="true"
                                                                        className="ml-auto"
                                                                    />
                                                                )}
                                                            </Button>
                                                        ),
                                                    )}
                                                </div>
                                            </div>
                                            {statusChanged && (
                                                <input
                                                    type="hidden"
                                                    name="status"
                                                    value={draftStatus}
                                                />
                                            )}
                                            <InputError
                                                id="net-type-status-error"
                                                role="alert"
                                                className="text-brand-red dark:text-brand-red"
                                                message={errors.status}
                                            />
                                            {statusChanged && (
                                                <div
                                                    key={draftStatus}
                                                    className="flex items-start gap-2 rounded-lg bg-brand-blue-light p-3"
                                                >
                                                    <input
                                                        id="confirm-net-type-status"
                                                        type="checkbox"
                                                        required
                                                        className="mt-0.5 size-4 shrink-0 accent-brand-blue"
                                                    />
                                                    <label
                                                        htmlFor="confirm-net-type-status"
                                                        className="text-sm text-brand-blue"
                                                    >
                                                        {draftStatus ===
                                                        'discontinued'
                                                            ? 'I confirm this net type will be discontinued and cannot be reactivated.'
                                                            : 'I confirm this status change for future allocations.'}
                                                    </label>
                                                </div>
                                            )}
                                        </div>
                                    )}
                                    <DialogFooter
                                        className={
                                            statusOpen
                                                ? 'sticky bottom-0 z-10 bg-white py-2'
                                                : undefined
                                        }
                                    >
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
        </div>
    );
}
