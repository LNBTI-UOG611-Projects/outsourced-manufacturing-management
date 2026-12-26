import { useForm } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import QualificationList from '@/components/accounts/qualification-list';
import { useCallback, useEffect, useState, type FormEvent } from 'react';
import QualificationsCapacityController from '@/actions/App/Http/Controllers/Supervisor/QualificationsCapacityController';
import SearchOptions from '@/components/accounts/search-options';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    availableQualificationTypes,
    editQualificationDrafts,
    type Qualification,
    type QualificationStatus,
} from '@/lib/worker-qualifications';

type Detail = {
    worker_id: string;
    qualifications: Qualification[];
    netTypes: { net_type_id: string; type_name: string }[];
};
type Editor = { mode: 'add' } | { mode: 'edit'; qualification: Qualification };

export default function WorkerQualifications({
    worker,
    readOnly = false,
    endpoint,
}: {
    worker: { user_id: string; name: string };
    readOnly?: boolean;
    endpoint?: string;
}) {
    const [detail, setDetail] = useState<Detail | null>(null);
    const [error, setError] = useState('');
    const [loading, setLoading] = useState(true);
    const [editor, setEditor] = useState<Editor | null>(null);
    const form = useForm({
        net_type_id: '',
        weekly_capacity: '',
        status: 'qualified' as QualificationStatus,
        confirmed: false,
    });
    const load = useCallback(
        async (signal?: AbortSignal) => {
            setLoading(true);
            setError('');
            try {
                const response = await fetch(
                    endpoint ??
                        QualificationsCapacityController.show.url(
                            worker.user_id,
                        ),
                    {
                        signal,
                        credentials: 'same-origin',
                        cache: 'no-store',
                        headers: {
                            Accept: 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                    },
                );
                if (!response.ok)
                    throw new Error('Unable to load qualifications.');
                const data: Detail = await response.json();
                if (data.worker_id !== worker.user_id)
                    throw new Error('Unexpected Worker.');
                setDetail(data);
            } catch {
                if (!signal?.aborted)
                    setError(
                        'Unable to load qualifications. Please try again.',
                    );
            } finally {
                if (!signal?.aborted) setLoading(false);
            }
        },
        [worker.user_id, endpoint],
    );
    useEffect(() => {
        const controller = new AbortController();
        void load(controller.signal);
        return () => controller.abort();
    }, [load]);

    function open(next: Editor) {
        if (readOnly || !detail || form.processing) return;
        form.clearErrors();
        form.setData({
            net_type_id: '',
            weekly_capacity:
                next.mode === 'add'
                    ? ''
                    : String(next.qualification.weekly_capacity),
            status:
                next.mode === 'add' ? 'qualified' : next.qualification.status,
            confirmed: false,
        });
        setEditor(next);
    }
    const saved = {
        preserveScroll: true,
        onSuccess: () => {
            setEditor(null);
            void load();
        },
    };
    function submit(event: FormEvent) {
        event.preventDefault();
        if (readOnly || !editor || !detail || form.processing) return;
        if (editor.mode === 'add') {
            form.transform((data) => ({
                net_type_id: data.net_type_id,
                weekly_capacity: data.weekly_capacity,
            }));
            form.post(
                QualificationsCapacityController.store.url(worker.user_id),
                saved,
            );
        } else {
            const selected = editor.qualification;
            form.transform((data) => ({
                qualifications: editQualificationDrafts(
                    detail.qualifications,
                    selected.qualification_id,
                    {
                        weekly_capacity: data.weekly_capacity,
                        status: data.status,
                    },
                ),
                confirmed: data.confirmed,
            }));
            form.patch(
                QualificationsCapacityController.update.url(worker.user_id),
                saved,
            );
        }
    }
    const available = detail
        ? availableQualificationTypes(detail.netTypes, detail.qualifications)
        : [];
    const errors = (
        <>
            {Object.entries(form.errors).map(([field, message]) => (
                <p key={field} role="alert" className="text-sm text-brand-red">
                    {message}
                </p>
            ))}
        </>
    );

    return (
        <section
            aria-labelledby={`worker-qualifications-${worker.user_id}`}
            className="space-y-3"
        >
            <div className="flex flex-wrap items-center justify-between gap-2">
                <h2
                    id={`worker-qualifications-${worker.user_id}`}
                    className="text-base font-semibold text-brand-blue"
                >
                    Qualifications &amp; Weekly Capacity
                </h2>
                {!readOnly && detail && !loading && !error && (
                    <Button
                        type="button"
                        size="sm"
                        disabled={available.length === 0 || form.processing}
                        onClick={() => open({ mode: 'add' })}
                    >
                        <Plus aria-hidden="true" className="size-4" />
                        Add Qualification
                    </Button>
                )}
            </div>
            {loading ? (
                <div
                    role="status"
                    aria-label="Loading qualifications"
                    className="h-16 animate-pulse rounded-lg bg-ash-100"
                />
            ) : error ? (
                <div role="alert" className="space-y-2">
                    <p className="text-sm text-brand-red">{error}</p>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        onClick={() => void load()}
                    >
                        Try again
                    </Button>
                </div>
            ) : detail?.qualifications.length === 0 ? (
                <p className="text-sm text-ash-500">
                    {readOnly
                        ? 'No qualifications recorded.'
                        : 'No qualifications yet. Add an active NET type and its weekly capacity to get started.'}
                </p>
            ) : (
                <QualificationList
                    qualifications={detail?.qualifications ?? []}
                    busy={form.processing}
                    onEdit={
                        readOnly
                            ? undefined
                            : (qualification) =>
                                  open({ mode: 'edit', qualification })
                    }
                />
            )}
            {!readOnly && editor && (
                <form
                    onSubmit={submit}
                    aria-label={
                        editor.mode === 'add'
                            ? 'Add Qualification'
                            : 'Edit Qualification'
                    }
                    className="space-y-3 rounded-lg border border-ash-200 bg-ash-50 p-3"
                >
                    <h3 className="text-sm font-semibold text-brand-blue">
                        {editor.mode === 'add'
                            ? 'Add Qualification'
                            : 'Edit Qualification'}
                    </h3>
                    <div className="grid items-end gap-3 sm:grid-cols-[minmax(0,1fr)_8rem_auto]">
                        <div className="min-w-0 space-y-1">
                            <Label
                                htmlFor="qualification-net-type"
                                className="text-xs"
                            >
                                NET Type
                            </Label>
                            {editor.mode === 'add' ? (
                                <SearchOptions
                                    id="qualification-net-type"
                                    value={form.data.net_type_id}
                                    onChange={(value) =>
                                        form.setData('net_type_id', value)
                                    }
                                    placeholder="Select NET Type"
                                    options={available.map((type) => ({
                                        value: type.net_type_id,
                                        label: type.type_name,
                                    }))}
                                />
                            ) : (
                                <Input
                                    id="qualification-net-type"
                                    readOnly
                                    value={editor.qualification.type_name}
                                    className="bg-white"
                                />
                            )}
                        </div>
                        <div className="space-y-1">
                            <Label
                                htmlFor="qualification-capacity"
                                className="text-xs"
                            >
                                Capacity/week
                            </Label>
                            <Input
                                id="qualification-capacity"
                                type="number"
                                min={1}
                                max={2147483647}
                                step={1}
                                required
                                disabled={form.processing}
                                value={form.data.weekly_capacity}
                                onChange={(event) =>
                                    form.setData(
                                        'weekly_capacity',
                                        event.target.value,
                                    )
                                }
                            />
                        </div>
                        {editor.mode === 'edit' && (
                            <button
                                type="button"
                                role="switch"
                                aria-checked={form.data.status === 'qualified'}
                                aria-label="Qualification status"
                                disabled={form.processing}
                                onClick={() =>
                                    form.setData(
                                        'status',
                                        form.data.status === 'qualified'
                                            ? 'disqualified'
                                            : 'qualified',
                                    )
                                }
                                className="flex min-h-10 items-center gap-2 rounded-md px-1 text-sm focus-visible:outline-2 focus-visible:outline-brand-blue"
                            >
                                <span
                                    aria-hidden="true"
                                    className={`flex h-6 w-11 rounded-full p-0.5 ${form.data.status === 'qualified' ? 'bg-green-700' : 'bg-brand-red'}`}
                                >
                                    <span
                                        className={`size-5 rounded-full bg-white transition-transform ${form.data.status === 'qualified' ? 'translate-x-5' : ''}`}
                                    />
                                </span>
                                {form.data.status === 'qualified'
                                    ? 'Qualified'
                                    : 'Disqualified'}
                            </button>
                        )}
                    </div>
                    {editor.mode === 'edit' && (
                        <div className="flex items-center gap-2">
                            <Checkbox
                                id="confirm-qualification-change"
                                checked={form.data.confirmed}
                                disabled={form.processing}
                                onCheckedChange={(checked) =>
                                    form.setData('confirmed', checked === true)
                                }
                            />
                            <Label
                                htmlFor="confirm-qualification-change"
                                className="text-xs font-normal"
                            >
                                I confirm this qualification change
                            </Label>
                        </div>
                    )}
                    {errors}
                    <div className="flex justify-end gap-2">
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            disabled={form.processing}
                            onClick={() => setEditor(null)}
                        >
                            Cancel
                        </Button>
                        <Button
                            type="submit"
                            size="sm"
                            disabled={
                                form.processing ||
                                (editor.mode === 'add'
                                    ? !form.data.net_type_id
                                    : !form.data.confirmed)
                            }
                        >
                            {form.processing ? 'Saving...' : 'Save'}
                        </Button>
                    </div>
                </form>
            )}
        </section>
    );
}
