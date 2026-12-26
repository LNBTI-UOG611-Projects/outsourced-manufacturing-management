import { useForm } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import {
    Dialog,
    DialogContent,
    DialogHeader,
    DialogTitle,
    DialogDescription,
} from '@/components/ui/dialog';
import type { ManufacturingNet } from '@/lib/worker-manufacturing';

export default function NetProblemDialog({
    net,
    onClose,
}: {
    net: ManufacturingNet;
    onClose: () => void;
}) {
    const form = useForm({
        submission_id: crypto.randomUUID(),
        description: '',
    });
    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open && !form.processing) onClose();
            }}
        >
            <DialogContent
                className="application-shell flex max-h-[90dvh] flex-col gap-0 overflow-hidden rounded-2xl border-ash-200 bg-white p-0 text-brand-blue sm:max-w-lg"
                overlayClassName="bg-brand-blue/45 backdrop-blur-sm"
            >
                <DialogHeader className="shrink-0 border-b border-ash-100 p-5 pr-12">
                    <DialogTitle>Report Manufacturing Problem</DialogTitle>
                    <DialogDescription>
                        {net.net_number} · {net.type_name}
                    </DialogDescription>
                </DialogHeader>
                <form
                    className="flex min-h-0 flex-col"
                    onSubmit={(event) => {
                        event.preventDefault();
                        if (!form.processing)
                            form.post(`/worker/items/${net.item_id}/defects`, {
                                preserveScroll: true,
                                onSuccess: onClose,
                            });
                    }}
                >
                    <div className="account-dialog-scroll min-h-0 space-y-3 overflow-y-auto p-5">
                        <Label htmlFor="net-defect-description">
                            Describe the manufacturing defect
                        </Label>
                        <textarea
                            id="net-defect-description"
                            required
                            minLength={10}
                            maxLength={2000}
                            value={form.data.description}
                            onChange={(event) =>
                                form.setData('description', event.target.value)
                            }
                            className="min-h-32 w-full rounded-lg border border-ash-200 bg-white p-3 text-sm focus:border-brand-blue focus:outline-none"
                        />
                        <p className="text-xs text-ash-600">
                            Manufacturing will pause until your Supervisor
                            inspects the problem.
                        </p>
                        {Object.entries(form.errors).map(([key, error]) => (
                            <p
                                key={key}
                                role="alert"
                                className="text-sm text-brand-red"
                            >
                                {error}
                            </p>
                        ))}
                    </div>
                    <div className="flex shrink-0 justify-end gap-2 border-t border-ash-100 p-4">
                        <Button
                            type="button"
                            variant="destructive"
                            className="bg-brand-red text-white hover:bg-brand-red-hover"
                            disabled={form.processing}
                            onClick={onClose}
                        >
                            Cancel
                        </Button>
                        <Button
                            type="submit"
                            className="bg-brand-blue text-white hover:bg-brand-blue-hover"
                            disabled={
                                form.processing ||
                                form.data.description.trim().length < 10
                            }
                        >
                            Report Problem
                        </Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    );
}
