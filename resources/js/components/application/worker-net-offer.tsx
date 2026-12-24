import { useForm } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import type { Net } from '@/components/manufacturing/distribution-workspace';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { workerOfferLines } from '@/lib/worker-net-offer';
import { deliver } from '@/routes/driver/stock-route';

export default function WorkerNetOffer({
    assignment,
    stock,
    worker,
    items,
    visitId,
    navigation,
    onClose,
}: {
    assignment: string;
    stock: string;
    worker: string;
    items: Net[];
    visitId: string | null;
    navigation: Record<string, string>;
    onClose: () => void;
}) {
    const eligible = items.filter((item) => item.eligible);
    const [selected, setSelected] = useState<string[]>([]);
    const [review, setReview] = useState(false);
    const [network, setNetwork] = useState(false);
    const form = useForm({
        submission_id: '',
        stock_id: stock,
        confirmed: true,
        items: [] as ReturnType<typeof workerOfferLines>,
        reason: '',
    });
    const lines = workerOfferLines(eligible, selected);
    const busy = form.processing || network;
    const all = eligible.length > 0 && lines.length === eligible.length;

    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (
            !review ||
            !visitId ||
            form.processing ||
            form.data.items.length === 0
        )
            return;
        form.post(
            deliver.url({ assignmentId: assignment, visitId }) +
                '?' +
                new URLSearchParams(navigation),
            {
                preserveScroll: true,
                onSuccess: onClose,
                onNetworkError: () => {
                    setNetwork(true);
                    return false;
                },
            },
        );
    }

    return (
        <Dialog open onOpenChange={(open) => !open && !busy && onClose()}>
            <DialogContent
                className="application-shell flex max-h-[90dvh] flex-col gap-0 overflow-hidden rounded-2xl border-ash-200 bg-white p-0 text-brand-blue sm:max-w-2xl"
                overlayClassName="bg-brand-blue/45 backdrop-blur-sm"
            >
                <DialogHeader className="shrink-0 border-b border-ash-100 p-5 pr-10 text-left sm:p-6 sm:pr-10">
                    <DialogTitle>
                        {review ? 'Confirm NET offer' : 'Offer NETs to Worker'}
                    </DialogTitle>
                    <DialogDescription>
                        {worker}. Custody stays with you until the Worker
                        confirms receipt.
                    </DialogDescription>
                </DialogHeader>
                <form
                    onSubmit={submit}
                    className="flex min-h-0 flex-1 flex-col"
                >
                    <div className="account-dialog-scroll min-h-0 space-y-3 overflow-y-auto overscroll-contain p-5 sm:p-6">
                        {(Object.keys(form.errors).length > 0 || network) && (
                            <div
                                role="alert"
                                className="rounded-lg border border-brand-red bg-brand-red/10 p-3 text-sm text-brand-red"
                            >
                                {Object.entries(form.errors).map(
                                    ([key, error]) => (
                                        <p key={key}>{error}</p>
                                    ),
                                )}
                                {network && (
                                    <p>
                                        The response did not arrive. Retry this
                                        same offer to check whether it was
                                        saved.
                                    </p>
                                )}
                            </div>
                        )}
                        {review ? (
                            <>
                                <p className="font-medium">
                                    Offer {lines.length} NETs to {worker}?
                                </p>
                                <ul
                                    className="grid gap-2 sm:grid-cols-2"
                                    aria-label="NETs to offer"
                                >
                                    {eligible
                                        .filter((item) =>
                                            selected.includes(item.item_id),
                                        )
                                        .map((item) => (
                                            <li
                                                key={item.item_id}
                                                className="rounded-lg border border-ash-200 p-3 font-mono text-sm break-all"
                                            >
                                                {item.net}
                                            </li>
                                        ))}
                                </ul>
                            </>
                        ) : (
                            <>
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <label className="flex min-h-11 cursor-pointer items-center gap-3 text-sm font-medium">
                                        <Checkbox
                                            checked={
                                                all
                                                    ? true
                                                    : lines.length > 0
                                                      ? 'indeterminate'
                                                      : false
                                            }
                                            disabled={
                                                busy || eligible.length === 0
                                            }
                                            className="data-[state=checked]:border-green-600 data-[state=checked]:bg-green-600 data-[state=checked]:text-white data-[state=indeterminate]:border-green-600 data-[state=indeterminate]:bg-green-600 data-[state=indeterminate]:text-white"
                                            onCheckedChange={() =>
                                                setSelected(
                                                    all
                                                        ? []
                                                        : eligible.map(
                                                              (item) =>
                                                                  item.item_id,
                                                          ),
                                                )
                                            }
                                        />
                                        Select All
                                    </label>
                                    <p
                                        className="text-sm text-ash-600"
                                        aria-live="polite"
                                    >
                                        {lines.length} / {eligible.length}{' '}
                                        selected
                                    </p>
                                </div>
                                <div className="grid gap-2 sm:grid-cols-2">
                                    {eligible.map((item) => (
                                        <label
                                            key={item.item_id}
                                            className="flex min-h-11 cursor-pointer items-center gap-3 rounded-lg border border-ash-200 p-3 text-sm"
                                        >
                                            <Checkbox
                                                checked={selected.includes(
                                                    item.item_id,
                                                )}
                                                disabled={busy}
                                                className="data-[state=checked]:border-green-600 data-[state=checked]:bg-green-600 data-[state=checked]:text-white"
                                                onCheckedChange={(checked) =>
                                                    setSelected((current) =>
                                                        checked === true
                                                            ? [
                                                                  ...current,
                                                                  item.item_id,
                                                              ]
                                                            : current.filter(
                                                                  (id) =>
                                                                      id !==
                                                                      item.item_id,
                                                              ),
                                                    )
                                                }
                                            />
                                            <span className="min-w-0 font-mono break-all">
                                                {item.net}
                                            </span>
                                        </label>
                                    ))}
                                </div>
                                {eligible.length === 0 && (
                                    <p className="text-sm text-ash-600">
                                        No eligible NETs are available to offer.
                                    </p>
                                )}
                            </>
                        )}
                    </div>
                    <div className="flex shrink-0 flex-wrap justify-end gap-3 border-t border-ash-100 bg-white p-4 pb-[max(1rem,env(safe-area-inset-bottom))] sm:px-6">
                        <Button
                            type="button"
                            disabled={busy}
                            className="bg-brand-red text-white hover:bg-brand-red-hover dark:hover:bg-brand-red-hover"
                            onClick={() =>
                                review ? setReview(false) : onClose()
                            }
                        >
                            {review ? 'Review NETs' : 'Cancel'}
                        </Button>
                        {review ? (
                            <Button
                                type="submit"
                                disabled={
                                    form.processing ||
                                    !visitId ||
                                    form.data.items.length === 0
                                }
                                className="bg-brand-blue text-white hover:bg-brand-blue-hover dark:hover:bg-brand-blue-hover"
                            >
                                {form.processing
                                    ? 'Offering…'
                                    : network
                                      ? 'Retry offer'
                                      : 'Confirm Offer'}
                            </Button>
                        ) : (
                            <Button
                                type="button"
                                disabled={
                                    busy || !visitId || lines.length === 0
                                }
                                className="bg-brand-blue text-white hover:bg-brand-blue-hover dark:hover:bg-brand-blue-hover"
                                onClick={() => {
                                    form.clearErrors();
                                    form.setData({
                                        ...form.data,
                                        submission_id: crypto.randomUUID(),
                                        items: lines,
                                    });
                                    setReview(true);
                                }}
                            >
                                Review Offer
                            </Button>
                        )}
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    );
}
