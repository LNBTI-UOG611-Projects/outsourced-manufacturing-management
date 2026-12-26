import { useForm, usePage } from '@inertiajs/react';
import { PackageCheck } from 'lucide-react';
import {
    useCallback,
    useEffect,
    useRef,
    useState,
    type FormEvent,
} from 'react';
import StockReceiptController from '@/actions/App/Http/Controllers/Distribution/StockReceiptController';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { deliveryDate, receiptConfirmationTime } from '@/lib/driver-handovers';

type Offer = {
    type?: string;
    handover_id: string;
    route_name: string;
    worker_name: string;
    sender_name: string;
    type_name: string;
    offered_at: string;
    schedule_date?: string;
    offered_count?: number;
    stock_week?: string;
};
export type ReceiptOffer = Offer;
type Detail = {
    handover_id: string;
    status: string;
    items: { item_id: string; unique_net_no: string }[];
};

export default function PendingStockReceipts({
    providedOffers,
    compact = false,
    hideHeading = false,
    compactButtonLabel,
}: {
    providedOffers?: Offer[];
    compact?: boolean;
    hideHeading?: boolean;
    compactButtonLabel?: string;
} = {}) {
    const { pendingStockReceipts: pageOffers, auth } = usePage<{
        pendingStockReceipts?: Offer[];
        auth?: { user?: { role?: string } };
    }>().props;
    const pendingStockReceipts = providedOffers ?? pageOffers;
    const [offers, setOffers] = useState<Offer[]>([]);
    const [opened, setOpened] = useState(false);
    const [reviewPartial, setReviewPartial] = useState(false);
    const [summary, setSummary] = useState<{
        received: string[];
        notReceived: string[];
    } | null>(null);
    const [finalized, setFinalized] = useState<string[]>([]);
    const [detail, setDetail] = useState<Detail | null>(null);
    const [failure, setFailure] = useState('');
    const [selectedOffer, setSelectedOffer] = useState<Offer | null>(null);
    const detailRequest = useRef<AbortController | null>(null);
    const form = useForm({
        received_ids: [] as string[],
        confirmed: false,
        not_received_confirmed: false,
        missing_description: '',
    });
    const isDriver = auth?.user?.role === 'delivery_staff';
    const notReceived =
        detail?.items.filter(
            (item) => !form.data.received_ids.includes(item.item_id),
        ) ?? [];
    const isWorker = auth?.user?.role === 'outside_worker';
    const isSupervisor = auth?.user?.role === 'supervisor';
    const singleScroll = isWorker || isSupervisor;
    const isPartial =
        (isDriver || isWorker || isSupervisor) && notReceived.length > 0;
    const refresh = useCallback(async (signal?: AbortSignal) => {
        try {
            const response = await fetch(StockReceiptController.index.url(), {
                signal,
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
            });
            if (!response.ok)
                throw new Error(
                    'Pending NET receipts could not be loaded. Refresh to try again.',
                );
            const data: { offers: Offer[] } = await response.json();
            if (!signal?.aborted) setOffers(data.offers);
        } catch (error) {
            if (!signal?.aborted)
                setFailure(
                    error instanceof Error
                        ? error.message
                        : 'Pending receipts are unavailable.',
                );
        }
    }, []);
    useEffect(() => {
        const controller = new AbortController();
        if (pendingStockReceipts === undefined) void refresh(controller.signal);
        return () => {
            controller.abort();
            detailRequest.current?.abort();
        };
    }, [refresh, pendingStockReceipts]);
    async function open(offer: Offer) {
        detailRequest.current?.abort();
        const controller = new AbortController();
        detailRequest.current = controller;
        setSelectedOffer(offer);
        setSummary(null);
        setReviewPartial(false);
        setDetail(null);
        setFailure('');
        form.reset();
        form.clearErrors();
        setOpened(true);
        try {
            const response = await fetch(
                StockReceiptController.show.url({
                    handover: offer.handover_id,
                }),
                {
                    signal: controller.signal,
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json' },
                },
            );
            if (!response.ok)
                throw new Error(
                    'This offer is no longer available. Close and refresh.',
                );
            const data: Detail = await response.json();
            if (data.status !== 'pending')
                throw new Error('This receipt has already been verified.');
            if (!controller.signal.aborted) setDetail(data);
        } catch (error) {
            if (!controller.signal.aborted)
                setFailure(
                    error instanceof Error
                        ? error.message
                        : 'The offer could not be loaded.',
                );
        }
    }
    function submit(event: FormEvent) {
        event.preventDefault();
        if (!detail || form.processing || !form.data.confirmed) return;
        if (isPartial && !reviewPartial) {
            setReviewPartial(true);
            return;
        }
        if (
            isPartial &&
            (!form.data.not_received_confirmed ||
                form.data.missing_description.trim().length < 10)
        )
            return;
        form.post(
            StockReceiptController.confirm.url({
                handover: detail.handover_id,
            }),
            {
                preserveScroll: true,
                onSuccess: () => {
                    setFinalized((ids) => [...ids, detail.handover_id]);
                    setSummary({
                        received: detail.items
                            .filter((item) =>
                                form.data.received_ids.includes(item.item_id),
                            )
                            .map((item) => item.unique_net_no),
                        notReceived: notReceived.map(
                            (item) => item.unique_net_no,
                        ),
                    });
                    setReviewPartial(false);
                    setDetail(null);
                    if (pendingStockReceipts === undefined) void refresh();
                },
            },
        );
    }
    const currentOffers = (pendingStockReceipts ?? offers).filter(
        (offer) => !finalized.includes(offer.handover_id),
    );
    if (currentOffers.length === 0 && !failure && !opened) return null;
    return (
        <section
            className={
                compact
                    ? 'grid gap-2'
                    : 'grid gap-3 rounded-xl border border-ash-200 bg-white p-4 text-brand-blue sm:p-5'
            }
            aria-label="Pending NET receipts"
        >
            {!compact && !hideHeading && (
                <>
                    <h2 className="flex items-center gap-2 text-lg font-semibold">
                        <PackageCheck className="size-5" />
                        Verify NET receipts
                    </h2>
                    <p className="text-sm text-ash-500">
                        Check the physical NET numbers. Custody changes only
                        after your confirmation.
                    </p>
                </>
            )}
            {failure && !opened && (
                <p role="alert" className="text-sm text-brand-red">
                    {failure}
                </p>
            )}
            {currentOffers.map((offer, index) =>
                compact ? (
                    <Button
                        key={offer.handover_id}
                        onClick={() => void open(offer)}
                        aria-label={`Verify receipt for ${offer.worker_name}, offer ${index + 1} of ${currentOffers.length}`}
                    >
                        <PackageCheck className="size-4" aria-hidden="true" />
                        {compactButtonLabel ?? 'Verify Receipt'}
                        {currentOffers.length > 1 ? ` (${index + 1})` : ''}
                    </Button>
                ) : (
                    <div
                        key={offer.handover_id}
                        className="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-ash-200 p-3"
                    >
                        <div className="min-w-0 text-sm">
                            <p className="font-semibold">
                                {offer.worker_name} · {offer.type_name}
                            </p>
                            <p className="text-ash-500">
                                From {offer.sender_name}
                            </p>
                            <p className="text-ash-500">{offer.route_name}</p>
                            {(isWorker || isSupervisor) && (
                                <p className="mt-1 text-xs text-ash-600">
                                    {offer.schedule_date &&
                                        deliveryDate(offer.schedule_date)}{' '}
                                    {offer.offered_count !== undefined && (
                                        <span>
                                            {' '}
                                            / {offer.offered_count} NETs offered
                                        </span>
                                    )}
                                </p>
                            )}
                            {isSupervisor && (
                                <p className="mt-1 text-xs text-ash-600">
                                    Original stock week:{' '}
                                    {offer.stock_week
                                        ? deliveryDate(offer.stock_week)
                                        : 'See stock history'}{' '}
                                    · Offered:{' '}
                                    {receiptConfirmationTime(offer.offered_at)}
                                </p>
                            )}
                        </div>
                        <Button onClick={() => void open(offer)}>
                            <PackageCheck className="size-4" />
                            {compactButtonLabel ?? 'Verify Receipt'}
                        </Button>
                    </div>
                ),
            )}
            <Dialog
                open={opened}
                onOpenChange={(value) => {
                    if (!form.processing) {
                        if (!value) {
                            detailRequest.current?.abort();
                            setDetail(null);
                        }
                        setOpened(value);
                    }
                }}
            >
                <DialogContent
                    aria-describedby={undefined}
                    className="max-h-[90dvh] overflow-hidden border-ash-200 bg-white p-0 text-brand-blue sm:max-w-xl"
                    overlayClassName="bg-brand-blue/45 backdrop-blur-sm"
                >
                    <div className="account-dialog-scroll max-h-[90dvh] overflow-y-auto overscroll-contain p-5 sm:p-6">
                        <DialogHeader>
                            <DialogTitle>
                                {summary
                                    ? 'Receipt finalized'
                                    : reviewPartial
                                      ? 'Confirm Partial Receipt'
                                      : 'Verify received NETs'}
                            </DialogTitle>
                        </DialogHeader>
                        <p className="mt-3 text-sm font-medium">
                            {selectedOffer?.worker_name} ·{' '}
                            {selectedOffer?.type_name}
                        </p>
                        {failure && (
                            <p
                                role="alert"
                                className="mt-3 text-sm text-brand-red"
                            >
                                {failure}
                            </p>
                        )}
                        {!detail && !failure && !summary && (
                            <p className="py-5 text-sm text-ash-500">
                                Loading NET numbers…
                            </p>
                        )}
                        {summary && (
                            <div className="mt-4 space-y-4">
                                <p className="text-sm font-medium">
                                    Received: {summary.received.length} NETs /
                                    Not received: {summary.notReceived.length}{' '}
                                    NETs
                                </p>
                                <div
                                    className={
                                        singleScroll
                                            ? 'space-y-3'
                                            : 'account-dialog-scroll max-h-[45dvh] space-y-3 overflow-y-auto pr-2'
                                    }
                                >
                                    <div>
                                        <h3 className="font-medium">
                                            Received NETs
                                        </h3>
                                        <p className="mt-1 font-mono text-sm break-words">
                                            {summary.received.join(', ') ||
                                                'None'}
                                        </p>
                                    </div>
                                    <div>
                                        <h3 className="font-medium">
                                            NETs not received
                                        </h3>
                                        <p className="mt-1 font-mono text-sm break-words">
                                            {summary.notReceived.join(', ') ||
                                                'None'}
                                        </p>
                                    </div>
                                </div>
                                <p className="text-sm text-ash-600">
                                    Only received NETs transferred to you. NETs
                                    not received remain with the sender. This
                                    receipt is finalized.
                                </p>
                                <Button
                                    className="bg-brand-blue text-white hover:bg-brand-blue-hover dark:hover:bg-brand-blue-hover"
                                    onClick={() => setOpened(false)}
                                >
                                    Done
                                </Button>
                            </div>
                        )}
                        {detail && (
                            <form onSubmit={submit} className="mt-4 grid gap-4">
                                {!reviewPartial && (
                                    <>
                                        <div className="flex flex-wrap items-center justify-between gap-2">
                                            <p className="text-sm">
                                                Received{' '}
                                                {form.data.received_ids.length}{' '}
                                                / {detail.items.length}
                                            </p>
                                            {isWorker ? (
                                                <label className="flex min-h-11 cursor-pointer items-center gap-3 text-sm font-medium">
                                                    <Checkbox
                                                        aria-label="Select All"
                                                        disabled={
                                                            form.processing ||
                                                            detail.items
                                                                .length === 0
                                                        }
                                                        checked={
                                                            form.data
                                                                .received_ids
                                                                .length ===
                                                                detail.items
                                                                    .length &&
                                                            detail.items
                                                                .length > 0
                                                                ? true
                                                                : form.data
                                                                        .received_ids
                                                                        .length >
                                                                    0
                                                                  ? 'indeterminate'
                                                                  : false
                                                        }
                                                        className="data-[state=checked]:border-green-600 data-[state=checked]:bg-green-600 data-[state=checked]:text-white data-[state=indeterminate]:bg-green-600 data-[state=indeterminate]:text-white"
                                                        onCheckedChange={() =>
                                                            form.setData({
                                                                received_ids:
                                                                    form.data
                                                                        .received_ids
                                                                        .length ===
                                                                    detail.items
                                                                        .length
                                                                        ? []
                                                                        : detail.items.map(
                                                                              (
                                                                                  item,
                                                                              ) =>
                                                                                  item.item_id,
                                                                          ),
                                                                confirmed: false,
                                                                not_received_confirmed: false,
                                                                missing_description:
                                                                    '',
                                                            })
                                                        }
                                                    />
                                                    Select All
                                                </label>
                                            ) : (
                                                <Button
                                                    type="button"
                                                    variant="ghost"
                                                    size="sm"
                                                    disabled={
                                                        form.processing ||
                                                        detail.items.length ===
                                                            0
                                                    }
                                                    className="text-brand-blue hover:bg-brand-blue-light hover:text-brand-blue"
                                                    onClick={() =>
                                                        form.setData({
                                                            received_ids:
                                                                form.data
                                                                    .received_ids
                                                                    .length ===
                                                                detail.items
                                                                    .length
                                                                    ? []
                                                                    : detail.items.map(
                                                                          (
                                                                              item,
                                                                          ) =>
                                                                              item.item_id,
                                                                      ),
                                                            confirmed: false,
                                                            not_received_confirmed: false,
                                                            missing_description:
                                                                '',
                                                        })
                                                    }
                                                >
                                                    {form.data.received_ids
                                                        .length ===
                                                    detail.items.length
                                                        ? 'Deselect All'
                                                        : 'Select All'}
                                                </Button>
                                            )}
                                        </div>
                                        <div
                                            className={
                                                singleScroll
                                                    ? 'grid gap-2 sm:grid-cols-2'
                                                    : 'account-dialog-scroll grid max-h-[40dvh] gap-2 overflow-y-auto overscroll-contain pr-2 sm:grid-cols-2'
                                            }
                                        >
                                            {detail.items.map((item) => (
                                                <label
                                                    key={item.item_id}
                                                    className={`flex min-h-11 cursor-pointer items-center gap-3 rounded-lg border p-3 text-sm ${form.data.received_ids.includes(item.item_id) ? 'border-green-300 bg-green-50' : 'border-ash-200 bg-white'}`}
                                                >
                                                    <Checkbox
                                                        disabled={
                                                            form.processing
                                                        }
                                                        checked={form.data.received_ids.includes(
                                                            item.item_id,
                                                        )}
                                                        className="data-[state=checked]:border-green-600 data-[state=checked]:bg-green-600 data-[state=checked]:text-white"
                                                        onCheckedChange={(
                                                            checked,
                                                        ) => {
                                                            form.setData(
                                                                'received_ids',
                                                                checked
                                                                    ? [
                                                                          ...form
                                                                              .data
                                                                              .received_ids,
                                                                          item.item_id,
                                                                      ]
                                                                    : form.data.received_ids.filter(
                                                                          (
                                                                              id,
                                                                          ) =>
                                                                              id !==
                                                                              item.item_id,
                                                                      ),
                                                            );
                                                            form.setData(
                                                                'not_received_confirmed',
                                                                false,
                                                            );
                                                            form.setData(
                                                                'confirmed',
                                                                false,
                                                            );
                                                        }}
                                                    />
                                                    <span className="min-w-0 font-mono break-all">
                                                        {item.unique_net_no}
                                                    </span>
                                                </label>
                                            ))}
                                        </div>
                                    </>
                                )}
                                {reviewPartial && (
                                    <div className="space-y-3">
                                        <dl className="grid grid-cols-3 gap-2 rounded-xl bg-ash-50 p-3 text-sm">
                                            <div>
                                                <dt>Offered</dt>
                                                <dd className="font-semibold">
                                                    {detail.items.length} NETs
                                                </dd>
                                            </div>
                                            <div>
                                                <dt>Received</dt>
                                                <dd className="font-semibold">
                                                    {
                                                        form.data.received_ids
                                                            .length
                                                    }{' '}
                                                    NETs
                                                </dd>
                                            </div>
                                            <div>
                                                <dt>Not received</dt>
                                                <dd className="font-semibold">
                                                    {notReceived.length} NETs
                                                </dd>
                                            </div>
                                        </dl>
                                        <h3 className="text-sm font-semibold">
                                            NETs not received
                                        </h3>
                                        <ul
                                            className={
                                                singleScroll
                                                    ? 'space-y-1 font-mono text-sm'
                                                    : 'account-dialog-scroll max-h-[30dvh] space-y-1 overflow-y-auto pr-2 font-mono text-sm'
                                            }
                                        >
                                            {notReceived.map((item) => (
                                                <li key={item.item_id}>
                                                    {item.unique_net_no}
                                                </li>
                                            ))}
                                        </ul>
                                        <p className="text-sm text-ash-600">
                                            {isSupervisor
                                                ? 'The listed NETs were not physically received at Company. They remain with the Driver. Physical receipt is separate from manufacturing-quality approval.'
                                                : selectedOffer?.type ===
                                                    'worker_to_driver'
                                                  ? 'The listed NETs were not physically collected. They remain with the Worker and do not become your responsibility.'
                                                  : isWorker
                                                    ? 'The listed NETs were not physically received. They remain with the Driver and do not become your responsibility.'
                                                    : 'This confirms that you did not physically receive the listed NETs from the Company. Those NETs will remain in Company custody and will not become your responsibility.'}
                                        </p>
                                        <div className="space-y-2">
                                            <Label htmlFor="missing-net-explanation">
                                                What was not received?
                                            </Label>
                                            <textarea
                                                className="min-h-24 w-full rounded-lg border border-ash-200 bg-white p-3 text-sm text-brand-blue focus:border-brand-blue focus:outline-none"
                                                id="missing-net-explanation"
                                                value={
                                                    form.data
                                                        .missing_description
                                                }
                                                maxLength={2000}
                                                minLength={10}
                                                disabled={form.processing}
                                                onChange={(event) =>
                                                    form.setData(
                                                        'missing_description',
                                                        event.target.value,
                                                    )
                                                }
                                                placeholder="Explain which NETs were not physically received."
                                            />
                                        </div>
                                        <div className="flex items-start gap-3 rounded-lg bg-brand-blue-light p-3">
                                            <Checkbox
                                                id="not-received-confirmed"
                                                checked={
                                                    form.data
                                                        .not_received_confirmed
                                                }
                                                disabled={form.processing}
                                                onCheckedChange={(checked) =>
                                                    form.setData(
                                                        'not_received_confirmed',
                                                        checked === true,
                                                    )
                                                }
                                            />
                                            <Label
                                                htmlFor="not-received-confirmed"
                                                className="text-sm leading-relaxed"
                                            >
                                                I confirm that the listed NETs
                                                were not physically received by
                                                me.
                                            </Label>
                                        </div>
                                    </div>
                                )}
                                {Object.values(form.errors).map((error) => (
                                    <p
                                        role="alert"
                                        key={error}
                                        className="text-sm text-brand-red"
                                    >
                                        {error}
                                    </p>
                                ))}
                                {!reviewPartial && (
                                    <div className="flex items-start gap-3 rounded-lg bg-brand-blue-light p-3">
                                        <Checkbox
                                            id="receipt-confirmed"
                                            disabled={form.processing}
                                            checked={form.data.confirmed}
                                            onCheckedChange={(checked) =>
                                                form.setData(
                                                    'confirmed',
                                                    checked === true,
                                                )
                                            }
                                        />
                                        <Label
                                            htmlFor="receipt-confirmed"
                                            className="text-sm leading-relaxed"
                                        >
                                            I independently checked these NET
                                            numbers and confirm my received and
                                            missing items. This receipt cannot
                                            be edited afterward.
                                        </Label>
                                    </div>
                                )}
                                <div className="flex flex-wrap justify-end gap-3">
                                    <Button
                                        type="button"
                                        variant="destructive"
                                        className="bg-brand-red text-white hover:bg-brand-red-hover hover:text-white dark:hover:bg-brand-red-hover"
                                        disabled={form.processing}
                                        onClick={() => {
                                            if (reviewPartial) {
                                                setReviewPartial(false);
                                                form.setData(
                                                    'not_received_confirmed',
                                                    false,
                                                );
                                            } else setOpened(false);
                                        }}
                                    >
                                        {reviewPartial
                                            ? 'Cancel / Review NETs'
                                            : 'Cancel'}
                                    </Button>
                                    <Button
                                        className="bg-brand-blue text-white hover:bg-brand-blue-hover hover:text-white dark:hover:bg-brand-blue-hover"
                                        disabled={
                                            form.processing ||
                                            !form.data.confirmed ||
                                            (reviewPartial &&
                                                (!form.data
                                                    .not_received_confirmed ||
                                                    form.data.missing_description.trim()
                                                        .length < 10))
                                        }
                                    >
                                        {form.processing
                                            ? 'Confirming…'
                                            : isDriver ||
                                                isWorker ||
                                                isSupervisor
                                              ? isPartial
                                                  ? 'Confirm Partial Receipt'
                                                  : 'Confirm Full Receipt'
                                              : 'Confirm receipt'}
                                    </Button>
                                </div>
                            </form>
                        )}
                    </div>
                </DialogContent>
            </Dialog>
        </section>
    );
}
