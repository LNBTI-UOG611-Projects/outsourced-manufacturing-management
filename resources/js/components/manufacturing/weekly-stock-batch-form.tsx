import { useForm } from '@inertiajs/react';
import { Check, ChevronDown, Pencil, Plus } from 'lucide-react';
import { useEffect, useId, useRef, useState, type FormEvent } from 'react';
import InputError from '@/components/input-error';
import ProductionWeekPicker from '@/components/manufacturing/production-week-picker';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { cn } from '@/lib/utils';
import { cancel, store, update } from '@/routes/supervisor/weekly-stock';

export type WeeklyStockWorker = {
    user_id: string;
    name: string;
    eligible: boolean;
};
type EditableBatch = {
    stock_id: string;
    outside_worker_id: string;
    worker_name: string;
    week_start_date: string;
    planned_quantity: number;
};

type Props = {
    zone: string | null;
    workers: WeeklyStockWorker[];
    currentWeek: string;
    maxPlannedQuantity: number;
    batch?: EditableBatch;
};

const fieldClass =
    'h-11 w-full rounded-lg border border-ash-300 bg-white px-3 text-sm text-soft-black focus-visible:border-brand-blue focus-visible:ring-2 focus-visible:ring-brand-blue/20 focus-visible:outline-none aria-invalid:border-brand-red disabled:opacity-60';
const pickerClass = cn(fieldClass, 'justify-between font-normal shadow-none');
const optionsClass = 'grid gap-1 rounded-lg border border-ash-200 bg-white p-1';
const batchStatuses = { planned: 'Planned', cancelled: 'Cancelled' } as const;

export default function WeeklyStockBatchForm({
    zone,
    workers,
    currentWeek,
    maxPlannedQuantity,
    batch,
}: Props) {
    const id = useId();
    const [open, setOpen] = useState(false);
    const [picker, setPicker] = useState<'worker' | 'week' | 'status' | null>(
        null,
    );
    const [workerSearch, setWorkerSearch] = useState('');
    const workerTrigger = useRef<HTMLButtonElement>(null);
    const workerSearchInput = useRef<HTMLInputElement>(null);
    const workerResults = useRef<HTMLDivElement>(null);
    const statusTrigger = useRef<HTMLButtonElement>(null);
    const weekTrigger = useRef<HTMLButtonElement>(null);
    const [draftStatus, setDraftStatus] =
        useState<keyof typeof batchStatuses>('planned');
    const [confirmed, setConfirmed] = useState(false);
    const submitting = useRef(false);
    const form = useForm({
        outside_worker_id: '',
        week_start_date: '',
        planned_quantity: '',
    });
    const cancellation = useForm({});
    const cancelling = draftStatus === 'cancelled';
    const processing = form.processing || cancellation.processing;
    const canSaveBatch = form.data.week_start_date >= currentWeek;
    const errors = form.errors as typeof form.errors & { batch?: string };
    const cancellationErrors = cancellation.errors as { batch?: string };
    const hasEligibleWorkers =
        open && workers.some((worker) => worker.eligible);
    const selectedWorker = open
        ? workers.find(
              (worker) => worker.user_id === form.data.outside_worker_id,
          )
        : undefined;
    const terms = workerSearch.trim().toLocaleLowerCase().split(/\s+/);
    const matchingWorkers =
        picker === 'worker'
            ? workers.filter((worker) => {
                  if (!worker.eligible) return false;
                  const searchable = worker.name.toLocaleLowerCase();

                  return terms.every((term) => searchable.includes(term));
              })
            : [];

    useEffect(() => {
        if (picker === 'worker') workerSearchInput.current?.focus();
    }, [picker]);

    function closePicker() {
        setPicker(null);
        const triggers = {
            worker: workerTrigger,
            week: weekTrigger,
            status: statusTrigger,
        };
        const trigger = picker && triggers[picker];
        trigger?.current?.focus();
    }

    function setDialogOpen(next: boolean) {
        if (!next && submitting.current) return;

        if (next) {
            form.setData({
                outside_worker_id: batch?.outside_worker_id ?? '',
                week_start_date: batch?.week_start_date ?? currentWeek,
                planned_quantity: batch ? String(batch.planned_quantity) : '',
            });
            form.clearErrors();
            cancellation.clearErrors();
            setDraftStatus('planned');
            setConfirmed(false);
            setPicker(null);
            setWorkerSearch('');
        }
        setOpen(next);
    }

    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (
            submitting.current ||
            (cancelling
                ? !confirmed
                : !selectedWorker?.eligible || !canSaveBatch)
        )
            return;

        submitting.current = true;
        const options = {
            preserveScroll: true,
            onSuccess: () => setOpen(false),
            onFinish: () => {
                submitting.current = false;
            },
        };
        if (batch && cancelling) {
            cancellation.post(cancel.url(batch.stock_id), options);
        } else if (batch) {
            form.patch(update.url(batch.stock_id), options);
        } else {
            form.post(store.url(), options);
        }
    }

    return (
        <Dialog open={open} onOpenChange={setDialogOpen}>
            <DialogTrigger asChild>
                {batch ? (
                    <Button
                        type="button"
                        size="sm"
                        variant="destructive"
                        className="gap-1.5 bg-brand-red text-white hover:bg-brand-red-hover dark:bg-brand-red dark:hover:bg-brand-red-hover"
                        aria-label={`Edit batch for ${batch.worker_name}`}
                    >
                        <Pencil aria-hidden="true" /> Edit
                    </Button>
                ) : (
                    <Button type="button" disabled={zone === null}>
                        <Plus aria-hidden="true" /> Set up batch
                    </Button>
                )}
            </DialogTrigger>
            <DialogContent
                className="application-shell max-h-[90dvh] overflow-y-auto rounded-2xl border-0 bg-white p-6 text-soft-black shadow-2xl shadow-brand-blue/25 sm:max-w-lg"
                overlayClassName="bg-brand-blue/45 backdrop-blur-sm"
                onEscapeKeyDown={(event) => {
                    if (!picker) return;
                    event.preventDefault();
                    closePicker();
                }}
            >
                <DialogHeader>
                    <DialogTitle className="pr-8 text-xl text-brand-blue">
                        {batch ? 'Edit planned batch' : 'Set up weekly batch'}
                    </DialogTitle>
                    <DialogDescription>
                        Set the planned quantity for one outside worker and
                        production week.
                    </DialogDescription>
                </DialogHeader>
                <form onSubmit={submit} className="space-y-5">
                    <InputError
                        role="alert"
                        message={
                            cancelling ? cancellationErrors.batch : errors.batch
                        }
                    />
                    <div className="grid gap-2">
                        <Label htmlFor={id + '-worker'}>Outside worker</Label>
                        <Button
                            id={id + '-worker'}
                            ref={workerTrigger}
                            type="button"
                            variant="outline"
                            className={pickerClass}
                            disabled={
                                processing || cancelling || !hasEligibleWorkers
                            }
                            aria-expanded={picker === 'worker'}
                            aria-controls={id + '-worker-options'}
                            aria-invalid={!!errors.outside_worker_id}
                            aria-describedby={
                                errors.outside_worker_id
                                    ? id + '-worker-error'
                                    : undefined
                            }
                            onClick={() => {
                                setWorkerSearch('');
                                setPicker(
                                    picker === 'worker' ? null : 'worker',
                                );
                            }}
                        >
                            <span className="truncate">
                                {selectedWorker?.name ??
                                    batch?.worker_name ??
                                    'Choose an outside worker'}
                                {selectedWorker && !selectedWorker.eligible
                                    ? ' (ineligible)'
                                    : ''}
                            </span>
                            <ChevronDown
                                aria-hidden="true"
                                className={cn(
                                    'text-ash-500',
                                    picker === 'worker' && 'rotate-180',
                                )}
                            />
                        </Button>
                        <div
                            id={id + '-worker-options'}
                            hidden={picker !== 'worker'}
                        >
                            {picker === 'worker' && (
                                <div className={optionsClass}>
                                    <Input
                                        ref={workerSearchInput}
                                        type="search"
                                        aria-label="Search outside workers"
                                        placeholder="Search by name"
                                        value={workerSearch}
                                        onChange={(event) =>
                                            setWorkerSearch(
                                                event.currentTarget.value,
                                            )
                                        }
                                        onKeyDown={(event) => {
                                            if (event.key === 'Enter')
                                                event.preventDefault();
                                            if (event.key === 'ArrowDown') {
                                                event.preventDefault();
                                                workerResults.current
                                                    ?.querySelector('button')
                                                    ?.focus();
                                            }
                                        }}
                                    />
                                    <div
                                        ref={workerResults}
                                        role="group"
                                        aria-label="Matching outside workers"
                                        className="flex max-h-29 flex-col gap-1 overflow-y-auto overscroll-contain"
                                    >
                                        {matchingWorkers.map((worker) => (
                                            <Button
                                                key={worker.user_id}
                                                type="button"
                                                variant="ghost"
                                                aria-pressed={
                                                    worker.user_id ===
                                                    form.data.outside_worker_id
                                                }
                                                className={cn(
                                                    'h-9 shrink-0 justify-start text-left',
                                                    worker.user_id ===
                                                        form.data
                                                            .outside_worker_id &&
                                                        'bg-brand-blue-light text-brand-blue',
                                                )}
                                                onClick={() => {
                                                    form.setData(
                                                        'outside_worker_id',
                                                        worker.user_id,
                                                    );
                                                    form.clearErrors(
                                                        'outside_worker_id',
                                                        'week_start_date',
                                                    );
                                                    closePicker();
                                                }}
                                            >
                                                <span
                                                    className="min-w-0 truncate"
                                                    title={worker.name}
                                                >
                                                    {worker.name}
                                                </span>
                                            </Button>
                                        ))}
                                    </div>
                                    <p
                                        role="status"
                                        className="px-2 text-xs text-ash-600"
                                    >
                                        {matchingWorkers.length === 0
                                            ? 'No workers match your search.'
                                            : matchingWorkers.length +
                                              (matchingWorkers.length === 1
                                                  ? ' worker found.'
                                                  : ' workers found.')}
                                    </p>
                                </div>
                            )}
                        </div>
                        {!hasEligibleWorkers && (
                            <p role="status" className="text-sm text-ash-600">
                                There are no eligible outside workers in your
                                authorized zone.
                            </p>
                        )}
                        <InputError
                            id={id + '-worker-error'}
                            role="alert"
                            message={errors.outside_worker_id}
                        />
                    </div>
                    <div className="grid grid-cols-2 items-start gap-3">
                        <div className="grid min-w-0 gap-2">
                            <span className="text-sm leading-none font-medium">
                                Zone
                            </span>
                            <span
                                aria-live="polite"
                                className="flex min-h-11 items-center rounded-lg border border-ash-200 bg-ash-50 px-3 py-2 text-sm [overflow-wrap:anywhere] text-ash-700"
                            >
                                {zone ?? 'Unavailable'}
                            </span>
                        </div>
                        <ProductionWeekPicker
                            id={id + '-week'}
                            className={pickerClass}
                            currentWeek={currentWeek}
                            value={form.data.week_start_date}
                            open={picker === 'week'}
                            disabled={processing || cancelling}
                            error={
                                cancelling
                                    ? undefined
                                    : (errors.week_start_date ??
                                      (!canSaveBatch && open
                                          ? 'Choose a current or future week.'
                                          : undefined))
                            }
                            triggerRef={weekTrigger}
                            onToggle={() =>
                                setPicker(picker === 'week' ? null : 'week')
                            }
                            onSelect={(week) => {
                                form.setData('week_start_date', week);
                                form.clearErrors('week_start_date');
                                closePicker();
                            }}
                        />
                    </div>
                    <div className="grid grid-cols-2 items-start gap-3">
                        <div className="grid min-w-0 gap-2">
                            <Label htmlFor={id + '-quantity'}>
                                Planned quantity
                            </Label>
                            <Input
                                id={id + '-quantity'}
                                type="number"
                                className={fieldClass}
                                required
                                disabled={processing || cancelling}
                                min={1}
                                max={maxPlannedQuantity}
                                step={1}
                                value={form.data.planned_quantity}
                                aria-invalid={!!errors.planned_quantity}
                                aria-describedby={
                                    errors.planned_quantity
                                        ? id + '-quantity-error'
                                        : undefined
                                }
                                onChange={(event) =>
                                    form.setData(
                                        'planned_quantity',
                                        event.currentTarget.value,
                                    )
                                }
                            />
                            <InputError
                                id={id + '-quantity-error'}
                                role="alert"
                                message={errors.planned_quantity}
                            />
                            {!cancelling &&
                                Number(form.data.planned_quantity) >
                                    maxPlannedQuantity &&
                                !errors.planned_quantity && (
                                    <p className="text-sm text-brand-red">
                                        Enter at most{' '}
                                        {maxPlannedQuantity.toLocaleString()}{' '}
                                        items to save.
                                    </p>
                                )}
                        </div>
                        {batch ? (
                            <div className="grid min-w-0 gap-2">
                                <Label htmlFor={id + '-status'}>Status</Label>
                                <Button
                                    id={id + '-status'}
                                    ref={statusTrigger}
                                    type="button"
                                    variant="outline"
                                    className={pickerClass}
                                    disabled={processing}
                                    aria-expanded={picker === 'status'}
                                    aria-controls={id + '-status-options'}
                                    onClick={() =>
                                        setPicker(
                                            picker === 'status'
                                                ? null
                                                : 'status',
                                        )
                                    }
                                >
                                    {batchStatuses[draftStatus]}
                                    <ChevronDown
                                        aria-hidden="true"
                                        className={cn(
                                            'text-ash-500',
                                            picker === 'status' && 'rotate-180',
                                        )}
                                    />
                                </Button>
                                <div
                                    id={id + '-status-options'}
                                    role="group"
                                    aria-label="Status options"
                                    hidden={picker !== 'status'}
                                >
                                    <div className={optionsClass}>
                                        {Object.entries(batchStatuses).map(
                                            ([status, label]) => (
                                                <Button
                                                    key={status}
                                                    type="button"
                                                    variant="ghost"
                                                    aria-pressed={
                                                        draftStatus === status
                                                    }
                                                    className={cn(
                                                        'justify-between',
                                                        draftStatus ===
                                                            status &&
                                                            'bg-brand-blue-light text-brand-blue',
                                                    )}
                                                    onClick={() => {
                                                        if (
                                                            draftStatus !==
                                                            status
                                                        ) {
                                                            setDraftStatus(
                                                                status ===
                                                                    'cancelled'
                                                                    ? 'cancelled'
                                                                    : 'planned',
                                                            );
                                                            setConfirmed(false);
                                                            cancellation.clearErrors();
                                                        }
                                                        closePicker();
                                                    }}
                                                >
                                                    {label}
                                                    {draftStatus === status && (
                                                        <Check aria-hidden="true" />
                                                    )}
                                                </Button>
                                            ),
                                        )}
                                    </div>
                                </div>
                            </div>
                        ) : (
                            <div className="grid gap-2">
                                <span className="text-sm leading-none font-medium">
                                    Status
                                </span>
                                <div className="flex h-11 items-center">
                                    <Badge
                                        variant="outline"
                                        className="border-brand-blue/20 bg-brand-blue-light text-brand-blue"
                                    >
                                        Planned
                                    </Badge>
                                </div>
                            </div>
                        )}
                    </div>
                    {cancelling && (
                        <div className="flex items-start gap-2 rounded-lg bg-brand-blue-light p-3">
                            <input
                                id={id + '-confirm-cancellation'}
                                type="checkbox"
                                required
                                checked={confirmed}
                                disabled={processing}
                                onChange={(event) =>
                                    setConfirmed(event.currentTarget.checked)
                                }
                                className="mt-0.5 size-4 shrink-0 accent-brand-blue"
                            />
                            <label
                                htmlFor={id + '-confirm-cancellation'}
                                className="text-sm text-brand-blue"
                            >
                                I confirm this batch will be permanently
                                cancelled and kept in the list.
                            </label>
                        </div>
                    )}
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            disabled={processing}
                            onClick={() => setDialogOpen(false)}
                        >
                            Close
                        </Button>
                        <Button
                            type="submit"
                            disabled={
                                processing ||
                                (cancelling
                                    ? !confirmed
                                    : !selectedWorker?.eligible ||
                                      !canSaveBatch)
                            }
                        >
                            {batch
                                ? processing
                                    ? 'Saving…'
                                    : 'Save changes'
                                : processing
                                  ? 'Creating…'
                                  : 'Create batch'}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
