import { useForm } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { Plus } from 'lucide-react';
import {
    Dialog,
    DialogContent,
    DialogHeader,
    DialogTitle,
    DialogDescription,
} from '@/components/ui/dialog';
import NetSectionDiagram from '@/components/manufacturing/net-section-diagram';
import {
    emptySections,
    initialSections,
    sectionOverall,
    sectionKeys,
    stageTarget,
    manufacturingMessage,
    type ManufacturingNet,
} from '@/lib/worker-manufacturing';
import { receiptConfirmationTime } from '@/lib/driver-handovers';

const primary =
    'bg-brand-blue text-white hover:bg-brand-blue-hover dark:hover:bg-brand-blue-hover';
const cancel =
    'bg-brand-red text-white hover:bg-brand-red-hover dark:hover:bg-brand-red-hover';

export default function NetManufacturingDialog({
    net,
    onClose,
}: {
    net: ManufacturingNet;
    onClose: () => void;
}) {
    const saved = initialSections(net);
    const [confirm, setConfirm] = useState<'direct' | 'manual' | null>(null);
    const form = useForm({
        submission_id: crypto.randomUUID(),
        expected_revision: net.revision,
        expected_progress_percent: net.progress_percent,
        sections: saved ?? emptySections(),
        confirmed: false,
    });
    const progress = saved
        ? sectionOverall(form.data.sections)
        : net.progress_percent;
    const editable = net.can_update && saved !== null;
    function save(complete = false, acknowledged = false) {
        if (form.processing) return;
        if ((complete || progress === 100) && !acknowledged) {
            setConfirm(complete ? 'direct' : 'manual');
            return;
        }
        form.transform((data) =>
            complete
                ? {
                      submission_id: data.submission_id,
                      expected_revision: data.expected_revision,
                      expected_progress_percent: data.expected_progress_percent,
                      confirmed: true,
                  }
                : { ...data, confirmed: acknowledged },
        );
        const options = {
            preserveScroll: true,
            onSuccess: onClose,
            onError: () => setConfirm(null),
        };
        if (complete)
            form.post(`/worker/my-nets/${net.item_id}/complete`, options);
        else form.patch(`/worker/my-nets/${net.item_id}/sections`, options);
    }
    return (
        <>
            <Dialog
                open
                onOpenChange={(open) => {
                    if (!open && !form.processing && !confirm) onClose();
                }}
            >
                <DialogContent
                    className="application-shell flex max-h-[90dvh] flex-col gap-0 overflow-hidden rounded-2xl border-ash-200 bg-white p-0 text-brand-blue sm:max-w-lg"
                    overlayClassName="bg-brand-blue/45 backdrop-blur-sm"
                >
                    <DialogHeader className="shrink-0 border-b border-ash-100 p-5 pr-12">
                        <DialogTitle>{net.net_number}</DialogTitle>
                        <DialogDescription className="text-ash-600">
                            {net.type_name} · Manufacturing
                        </DialogDescription>
                    </DialogHeader>
                    <div className="account-dialog-scroll min-h-0 space-y-4 overflow-y-auto p-5">
                        <div className="flex items-center justify-between">
                            <h3 className="text-sm font-medium">
                                Overall progress
                            </h3>
                            <span
                                className="text-xl font-semibold"
                                aria-live="polite"
                            >
                                {progress}%
                            </span>
                        </div>
                        <div
                            role="progressbar"
                            aria-label="Overall manufacturing progress"
                            aria-valuenow={progress}
                            aria-valuemin={0}
                            aria-valuemax={100}
                            className="h-2 overflow-hidden rounded-full bg-ash-100"
                        >
                            <div
                                className="h-full rounded-full bg-brand-blue transition-[width]"
                                style={{ width: `${progress}%` }}
                            />
                        </div>
                        {saved ? (
                            <>
                                <NetSectionDiagram
                                    values={form.data.sections}
                                    saved={saved}
                                    onSelect={(key) =>
                                        form.setData(
                                            'sections',
                                            stageTarget(
                                                saved,
                                                sectionKeys.indexOf(key) + 1,
                                            ),
                                        )
                                    }
                                    readOnly={!editable || form.processing}
                                />
                                <p className="text-center text-xs text-ash-500">
                                    Stages 1 to 5 in order. Each stage adds 20%.
                                </p>
                                <div className="flex flex-wrap justify-center gap-3 text-xs">
                                    <span className="text-green-700">
                                        Saved
                                    </span>
                                    <span className="text-brand-blue">
                                        Selected
                                    </span>
                                    <span className="text-ash-500">
                                        Not completed
                                    </span>
                                </div>
                                {editable && (
                                    <section className="space-y-3 rounded-xl border border-ash-200 p-4">
                                        <div className="flex items-center justify-between gap-3">
                                            <p className="text-sm font-medium">
                                                {progress / 20} / 5 stages
                                                complete
                                            </p>
                                            <Button
                                                type="button"
                                                size="icon"
                                                aria-label="Complete next stage"
                                                className={primary}
                                                disabled={
                                                    form.processing ||
                                                    progress === 100
                                                }
                                                onClick={() =>
                                                    form.setData(
                                                        'sections',
                                                        stageTarget(
                                                            saved,
                                                            progress / 20 + 1,
                                                        ),
                                                    )
                                                }
                                            >
                                                <Plus className="size-5" />
                                            </Button>
                                        </div>
                                        <p className="text-xs text-ash-600">
                                            Select the last stage you have
                                            finished, then save once. Earlier
                                            stages are included.
                                        </p>
                                        {progress > sectionOverall(saved) && (
                                            <Button
                                                type="button"
                                                variant="ghost"
                                                size="sm"
                                                disabled={form.processing}
                                                onClick={() =>
                                                    form.setData('sections', {
                                                        ...saved,
                                                    })
                                                }
                                            >
                                                Reset selection
                                            </Button>
                                        )}
                                    </section>
                                )}
                            </>
                        ) : (
                            <div className="rounded-xl bg-ash-50 p-4 text-sm text-ash-700">
                                Earlier progress does not have a compatible
                                sequential stage record. Its saved values have
                                been preserved.
                                {net.can_complete &&
                                    (!editable || progress < 100) && (
                                        <span className="mt-2 block">
                                            Ask your Supervisor to review it, or
                                            confirm completion once the whole
                                            NET is physically finished.
                                        </span>
                                    )}
                            </div>
                        )}
                        {net.status === 'completed' && (
                            <p className="rounded-lg bg-green-50 p-3 text-sm text-green-800">
                                {manufacturingMessage(net)}
                                {net.completed_at && (
                                    <span className="mt-1 block text-xs">
                                        {receiptConfirmationTime(
                                            net.completed_at,
                                        )}
                                    </span>
                                )}
                            </p>
                        )}
                        {net.problems.length > 0 && (
                            <div className="space-y-2 rounded-lg bg-brand-red-light p-3 text-sm text-brand-red">
                                <p className="font-medium">
                                    Manufacturing Problem Reported — Awaiting
                                    Supervisor Inspection
                                </p>
                                {net.problems.map((problem) => (
                                    <p key={problem.id} className="break-words">
                                        {problem.description}
                                        <span className="mt-1 block text-xs">
                                            Reported by{' '}
                                            {problem.reporter_name ??
                                                'Unknown reporter'}{' '}
                                            ·{' '}
                                            {problem.status === 'open'
                                                ? 'Open — Awaiting Inspection'
                                                : (problem.status ??
                                                  'Status unavailable')}
                                        </span>
                                        <span className="mt-1 block text-xs">
                                            {receiptConfirmationTime(
                                                problem.reported_at,
                                            )}
                                        </span>
                                    </p>
                                ))}
                            </div>
                        )}
                        {Object.entries(form.errors).map(([key, error]) => (
                            <p
                                role="alert"
                                key={key}
                                className="text-sm text-brand-red"
                            >
                                {error}
                            </p>
                        ))}
                    </div>
                    <div className="flex shrink-0 flex-wrap justify-end gap-2 border-t border-ash-100 p-4">
                        <Button
                            variant="destructive"
                            className={cancel}
                            disabled={form.processing}
                            onClick={onClose}
                        >
                            {net.can_update || net.can_complete
                                ? 'Cancel'
                                : 'Close'}
                        </Button>
                        {net.can_complete && (!editable || progress < 100) && (
                            <Button
                                variant="outline"
                                disabled={form.processing}
                                onClick={() => save(true)}
                            >
                                Complete NET
                            </Button>
                        )}
                        {editable && (
                            <Button
                                className={primary}
                                disabled={
                                    form.processing ||
                                    progress === sectionOverall(saved)
                                }
                                onClick={() => save(false)}
                            >
                                {progress === 100
                                    ? 'Complete NET'
                                    : 'Save Progress'}
                            </Button>
                        )}
                    </div>
                </DialogContent>
            </Dialog>
            <Dialog
                open={confirm !== null}
                onOpenChange={(open) => {
                    if (!open && !form.processing) setConfirm(null);
                }}
            >
                <DialogContent
                    className="application-shell rounded-2xl border-ash-200 bg-white text-brand-blue"
                    overlayClassName="bg-brand-blue/45 backdrop-blur-sm"
                >
                    <DialogHeader>
                        <DialogTitle>Complete {net.net_number}?</DialogTitle>
                        <DialogDescription>
                            Confirm that all five sections are physically
                            complete. The NET will remain with you awaiting
                            Driver collection.
                        </DialogDescription>
                    </DialogHeader>
                    <p className="text-sm">5 sections · 100% complete</p>
                    <div className="flex flex-wrap justify-end gap-2">
                        <Button
                            variant="destructive"
                            className={cancel}
                            disabled={form.processing}
                            onClick={() => setConfirm(null)}
                        >
                            Cancel
                        </Button>
                        <Button
                            className={primary}
                            disabled={form.processing}
                            onClick={() => save(confirm === 'direct', true)}
                        >
                            Confirm Completion
                        </Button>
                    </div>
                </DialogContent>
            </Dialog>
        </>
    );
}
