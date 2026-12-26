import { useForm } from '@inertiajs/react';
import { useId, useState } from 'react';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogHeader,
    DialogTitle,
    DialogDescription,
} from '@/components/ui/dialog';
import { cn } from '@/lib/utils';
import { workerOfferLines } from '@/lib/worker-net-offer';

export type CollectionOfferContext = {
    assignment_id: string;
    stock_id: string;
    eligible: { item_id: string; unique_net_no: string; status: string }[];
    ready: boolean;
};

export default function PreviousStockOffer({
    context,
    purpose = 'collection',
}: {
    context: CollectionOfferContext;
    purpose?: 'collection' | 'return';
}) {
    const [open, setOpen] = useState(false);
    const [review, setReview] = useState(false);
    const id = useId();
    const form = useForm({
        submission_id: '',
        confirmed: true,
        item_ids: [] as string[],
    });
    if (context.eligible.length === 0) return null;
    const selectedIds = workerOfferLines(
        context.eligible.map((item) => ({ ...item, eligible: true })),
        form.data.item_ids,
    ).map((line) => line.item_id);
    const selected = new Set(selectedIds);
    const all = selectedIds.length === context.eligible.length;
    return (
        <>
            <Button
                onClick={() => {
                    form.reset();
                    form.clearErrors();
                    setReview(false);
                    form.setData('submission_id', crypto.randomUUID());
                    setOpen(true);
                }}
            >
                {purpose === 'return'
                    ? 'Return Collected Stock to Company'
                    : 'Prepare Previous Stock for Collection'}
            </Button>
            <Dialog
                open={open}
                onOpenChange={(value) => !form.processing && setOpen(value)}
            >
                <DialogContent className="application-shell flex max-h-[90dvh] flex-col gap-0 overflow-hidden rounded-2xl border-ash-200 bg-white p-0 text-brand-blue sm:max-w-2xl">
                    <DialogHeader className="shrink-0 border-b border-ash-100 p-4 pr-10 text-left sm:p-5 sm:pr-10">
                        <DialogTitle>
                            {review
                                ? purpose === 'return'
                                    ? 'Confirm Company return offer'
                                    : 'Confirm collection offer'
                                : purpose === 'return'
                                  ? 'Return Collected Stock to Company'
                                  : 'Prepare Previous Stock for Collection'}
                        </DialogTitle>
                        <DialogDescription>
                            Custody stays with you until the{' '}
                            {purpose === 'return' ? 'Supervisor' : 'Driver'}{' '}
                            independently confirms receipt.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="account-dialog-scroll min-h-0 flex-1 space-y-3 overflow-y-auto overscroll-contain p-4 sm:p-5">
                        {Object.entries(form.errors).map(([key, error]) => (
                            <p
                                key={key}
                                role="alert"
                                className="text-sm text-brand-red"
                            >
                                {error}
                            </p>
                        ))}
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            {!review && (
                                <label
                                    htmlFor={`${id}-all`}
                                    className="flex min-h-11 cursor-pointer items-center gap-2 text-sm font-medium"
                                >
                                    <Checkbox
                                        id={`${id}-all`}
                                        disabled={form.processing}
                                        checked={
                                            all
                                                ? true
                                                : selectedIds.length > 0
                                                  ? 'indeterminate'
                                                  : false
                                        }
                                        className="data-[state=checked]:border-green-600 data-[state=checked]:bg-green-600 data-[state=checked]:text-white data-[state=indeterminate]:border-green-600 data-[state=indeterminate]:bg-green-600 data-[state=indeterminate]:text-white"
                                        onCheckedChange={() =>
                                            form.setData(
                                                'item_ids',
                                                all
                                                    ? []
                                                    : context.eligible.map(
                                                          (item) =>
                                                              item.item_id,
                                                      ),
                                            )
                                        }
                                    />
                                    {all ? 'Deselect All' : 'Select All'}
                                </label>
                            )}
                            <p
                                className="text-sm text-ash-600"
                                role="status"
                                aria-live="polite"
                                aria-atomic="true"
                            >
                                {selectedIds.length} / {context.eligible.length}{' '}
                                selected
                            </p>
                        </div>
                        {review ? (
                            <>
                                <p className="text-sm font-medium">
                                    Offer {selectedIds.length} NETs for
                                    independent{' '}
                                    {purpose === 'return'
                                        ? 'Supervisor'
                                        : 'Driver'}{' '}
                                    verification?
                                </p>
                                <ul
                                    className="grid gap-2 sm:grid-cols-2"
                                    aria-label="NETs to offer for collection"
                                >
                                    {context.eligible
                                        .filter((item) =>
                                            selected.has(item.item_id),
                                        )
                                        .map((item) => (
                                            <li
                                                key={item.item_id}
                                                className="rounded-lg border border-green-300 bg-green-50 px-3 py-2.5 font-mono text-sm break-all text-brand-blue"
                                            >
                                                {item.unique_net_no}
                                            </li>
                                        ))}
                                </ul>
                            </>
                        ) : (
                            <div
                                className="grid gap-2 sm:grid-cols-2"
                                role="group"
                                aria-label="NETs available for collection"
                            >
                                {context.eligible.map((item) => (
                                    <label
                                        key={item.item_id}
                                        htmlFor={`${id}-${item.item_id}`}
                                        className={cn(
                                            'flex min-h-11 min-w-0 cursor-pointer items-center gap-3 rounded-lg border px-3 py-2.5 text-sm transition-colors focus-within:ring-2 focus-within:ring-brand-blue focus-within:ring-offset-2',
                                            selected.has(item.item_id)
                                                ? 'border-green-300 bg-green-50 hover:bg-green-100'
                                                : 'border-ash-200 bg-white hover:bg-ash-50',
                                            form.processing &&
                                                'cursor-wait opacity-60',
                                        )}
                                    >
                                        <Checkbox
                                            id={`${id}-${item.item_id}`}
                                            disabled={form.processing}
                                            checked={selected.has(item.item_id)}
                                            className="shrink-0 data-[state=checked]:border-green-600 data-[state=checked]:bg-green-600 data-[state=checked]:text-white"
                                            onCheckedChange={(checked) =>
                                                form.setData(
                                                    'item_ids',
                                                    checked === true
                                                        ? [
                                                              ...selectedIds,
                                                              item.item_id,
                                                          ]
                                                        : selectedIds.filter(
                                                              (id) =>
                                                                  id !==
                                                                  item.item_id,
                                                          ),
                                                )
                                            }
                                        />
                                        <span className="min-w-0 font-mono font-medium break-all">
                                            {item.unique_net_no}
                                        </span>
                                    </label>
                                ))}
                            </div>
                        )}
                    </div>
                    <div className="flex shrink-0 flex-wrap justify-end gap-2 border-t border-ash-100 p-4 sm:p-5">
                        <Button
                            variant="destructive"
                            disabled={form.processing}
                            onClick={() =>
                                review ? setReview(false) : setOpen(false)
                            }
                        >
                            {review ? 'Review NETs' : 'Cancel'}
                        </Button>
                        <Button
                            className="bg-brand-blue text-white hover:bg-brand-blue-hover dark:hover:bg-brand-blue-hover"
                            disabled={
                                form.processing || selectedIds.length === 0
                            }
                            onClick={() => {
                                if (!review) {
                                    form.setData('item_ids', selectedIds);
                                    setReview(true);
                                    return;
                                }
                                form.transform((data) => ({
                                    ...data,
                                    item_ids: selectedIds,
                                }));
                                form.post(
                                    purpose === 'return'
                                        ? `/driver/routes/${context.assignment_id}/company-return/${context.stock_id}`
                                        : `/worker/stock-custody/${context.assignment_id}/${context.stock_id}/collection`,
                                    {
                                        preserveScroll: true,
                                        onSuccess: () => setOpen(false),
                                    },
                                );
                            }}
                        >
                            {review
                                ? purpose === 'return'
                                    ? 'Confirm Return Offer'
                                    : 'Confirm Offer'
                                : 'Review Offer'}
                        </Button>
                    </div>
                </DialogContent>
            </Dialog>
        </>
    );
}
