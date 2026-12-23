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

type Offer = {
    handover_id: string;
    route_name: string;
    worker_name: string;
    sender_name: string;
    type_name: string;
    offered_at: string;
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
}: { providedOffers?: Offer[]; compact?: boolean } = {}) {
    const { pendingStockReceipts: pageOffers } = usePage<{
        pendingStockReceipts?: Offer[];
    }>().props;
    const pendingStockReceipts = providedOffers ?? pageOffers;
    const [offers, setOffers] = useState<Offer[]>([]);
    const [opened, setOpened] = useState(false);
    const [detail, setDetail] = useState<Detail | null>(null);
    const [failure, setFailure] = useState('');
    const [selectedOffer, setSelectedOffer] = useState<Offer | null>(null);
    const detailRequest = useRef<AbortController | null>(null);
    const form = useForm({ received_ids: [] as string[], confirmed: false });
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
        form.post(
            StockReceiptController.confirm.url({
                handover: detail.handover_id,
            }),
            {
                preserveScroll: true,
                onSuccess: () => {
                    setOpened(false);
                    setDetail(null);
                    if (pendingStockReceipts === undefined) void refresh();
                },
            },
        );
    }
    const currentOffers = pendingStockReceipts ?? offers;
    if (currentOffers.length === 0 && !failure) return null;
    return (
        <section
            className={
                compact
                    ? 'grid gap-2'
                    : 'grid gap-3 rounded-xl border border-ash-200 bg-white p-4 text-brand-blue sm:p-5'
            }
            aria-label="Pending NET receipts"
        >
            {!compact && (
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
                        Verify Receipt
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
                        </div>
                        <Button onClick={() => void open(offer)}>
                            <PackageCheck className="size-4" />
                            Verify receipt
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
                            <DialogTitle>Verify received NETs</DialogTitle>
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
                        {!detail && !failure && (
                            <p className="py-5 text-sm text-ash-500">
                                Loading NET numbers…
                            </p>
                        )}
                        {detail && (
                            <form onSubmit={submit} className="mt-4 grid gap-4">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <p className="text-sm">
                                        Received {form.data.received_ids.length}{' '}
                                        / {detail.items.length}
                                    </p>
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="sm"
                                        disabled={
                                            form.processing ||
                                            detail.items.length === 0
                                        }
                                        className="text-brand-blue hover:bg-brand-blue-light hover:text-brand-blue"
                                        onClick={() =>
                                            form.setData({
                                                received_ids:
                                                    form.data.received_ids
                                                        .length ===
                                                    detail.items.length
                                                        ? []
                                                        : detail.items.map(
                                                              (item) =>
                                                                  item.item_id,
                                                          ),
                                                confirmed: false,
                                            })
                                        }
                                    >
                                        {form.data.received_ids.length ===
                                        detail.items.length
                                            ? 'Deselect All'
                                            : 'Select All'}
                                    </Button>
                                </div>
                                <div className="account-dialog-scroll grid max-h-[40dvh] gap-2 overflow-y-auto overscroll-contain pr-2 sm:grid-cols-2">
                                    {detail.items.map((item) => (
                                        <label
                                            key={item.item_id}
                                            className="flex min-h-11 items-center gap-3 rounded-lg border border-ash-200 p-3 text-sm"
                                        >
                                            <Checkbox
                                                disabled={form.processing}
                                                checked={form.data.received_ids.includes(
                                                    item.item_id,
                                                )}
                                                className="data-[state=checked]:border-green-600 data-[state=checked]:bg-green-600 data-[state=checked]:text-white"
                                                onCheckedChange={(checked) => {
                                                    form.setData(
                                                        'received_ids',
                                                        checked
                                                            ? [
                                                                  ...form.data
                                                                      .received_ids,
                                                                  item.item_id,
                                                              ]
                                                            : form.data.received_ids.filter(
                                                                  (id) =>
                                                                      id !==
                                                                      item.item_id,
                                                              ),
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
                                {Object.values(form.errors).map((error) => (
                                    <p
                                        role="alert"
                                        key={error}
                                        className="text-sm text-brand-red"
                                    >
                                        {error}
                                    </p>
                                ))}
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
                                        missing items. This receipt cannot be
                                        edited afterward.
                                    </Label>
                                </div>
                                <div className="flex justify-end gap-3">
                                    <Button
                                        type="button"
                                        variant="destructive"
                                        className="bg-brand-red text-white hover:bg-brand-red-hover hover:text-white dark:hover:bg-brand-red-hover"
                                        disabled={form.processing}
                                        onClick={() => setOpened(false)}
                                    >
                                        Cancel
                                    </Button>
                                    <Button
                                        className="bg-brand-blue text-white hover:bg-brand-blue-hover hover:text-white dark:hover:bg-brand-blue-hover"
                                        disabled={
                                            form.processing ||
                                            !form.data.confirmed
                                        }
                                    >
                                        {form.processing
                                            ? 'Confirming…'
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
