import { Head, router, useForm } from '@inertiajs/react';
import { useEffect, useState, type FormEvent } from 'react';
import { Pencil, Plus, Search } from 'lucide-react';
import QualificationsCapacityController from '@/actions/App/Http/Controllers/Supervisor/QualificationsCapacityController';
import SearchOptions from '@/components/accounts/search-options';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type QualificationStatus = 'qualified' | 'disqualified';
type Qualification = {
    qualification_id: string;
    net_type_id: string;
    type_name: string;
    weekly_capacity: number;
    status: QualificationStatus;
};
type Worker = {
    user_id: string;
    name: string;
    employee_code: string;
    profile_pic: string | null;
    qualifications: Qualification[];
};
type Draft = {
    qualification_id: string;
    weekly_capacity: string;
    status: QualificationStatus;
    expected_weekly_capacity: number;
    expected_status: QualificationStatus;
};
type Props = {
    workers: {
        data: Worker[];
        total: number;
        current_page: number;
        last_page: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    netTypes: { net_type_id: string; type_name: string }[];
    filters: { search: string };
    hasZone: boolean;
};
type Editor = { worker: Worker; mode: 'add' | 'bulk' };

export default function QualificationsCapacity({
    workers,
    netTypes,
    filters,
    hasZone,
}: Props) {
    const [search, setSearch] = useState(filters.search);
    const [editor, setEditor] = useState<Editor | null>(null);
    const form = useForm({
        net_type_id: '',
        weekly_capacity: '',
        qualifications: [] as Draft[],
        confirmed: false,
    });
    useEffect(() => setSearch(filters.search), [filters.search]);
    function open(worker: Worker, mode: Editor['mode']) {
        form.reset();
        form.clearErrors();
        form.setData({
            net_type_id: '',
            weekly_capacity: '',
            confirmed: false,
            qualifications: worker.qualifications.map((skill) => ({
                qualification_id: skill.qualification_id,
                weekly_capacity: String(skill.weekly_capacity),
                status: skill.status,
                expected_weekly_capacity: skill.weekly_capacity,
                expected_status: skill.status,
            })),
        });
        setEditor({ worker, mode });
    }
    function updateDraft(
        index: number,
        changes: Partial<Pick<Draft, 'weekly_capacity' | 'status'>>,
    ) {
        form.setData(
            'qualifications',
            form.data.qualifications.map((row, rowIndex) =>
                rowIndex === index ? { ...row, ...changes } : row,
            ),
        );
    }
    function submit(event: FormEvent) {
        event.preventDefault();
        if (!editor) return;
        const options = {
            preserveScroll: true,
            onSuccess: () => setEditor(null),
        };
        if (editor.mode === 'add') {
            form.transform((data) => ({
                net_type_id: data.net_type_id,
                weekly_capacity: data.weekly_capacity,
            }));
            form.post(
                QualificationsCapacityController.store.url(
                    editor.worker.user_id,
                ),
                options,
            );
        } else {
            form.transform((data) => ({
                qualifications: data.qualifications,
                confirmed: data.confirmed,
            }));
            form.patch(
                QualificationsCapacityController.update.url(
                    editor.worker.user_id,
                ),
                options,
            );
        }
    }
    function searchWorkers(event: FormEvent) {
        event.preventDefault();
        router.get(
            QualificationsCapacityController.index.url(),
            { search },
            { preserveState: true, replace: true },
        );
    }
    const availableTypes = (worker: Worker) =>
        netTypes.filter(
            (type) =>
                !worker.qualifications.some(
                    (skill) => skill.net_type_id === type.net_type_id,
                ),
        );
    return (
        <>
            <Head title="Qualifications & Capacity" />
            <div className="space-y-6 p-5 md:p-8">
                <h1 className="text-2xl font-semibold tracking-tight text-brand-blue md:text-3xl">
                    Qualifications &amp; Capacity
                </h1>
                {hasZone ? (
                    <>
                        <form
                            onSubmit={searchWorkers}
                            className="flex flex-wrap items-end gap-3 rounded-xl border border-ash-200 bg-white p-4"
                        >
                            <div className="min-w-48 flex-1 space-y-1">
                                <Label htmlFor="worker-search">
                                    Search Worker
                                </Label>
                                <Input
                                    id="worker-search"
                                    value={search}
                                    onChange={(event) =>
                                        setSearch(event.target.value)
                                    }
                                    maxLength={160}
                                    placeholder="Search by name"
                                />
                            </div>
                            <Button type="submit" variant="outline">
                                <Search aria-hidden="true" className="size-4" />{' '}
                                Search
                            </Button>
                            <Button
                                type="button"
                                variant="ghost"
                                onClick={() => {
                                    setSearch('');
                                    router.get(
                                        QualificationsCapacityController.index.url(),
                                        {},
                                        { preserveState: true, replace: true },
                                    );
                                }}
                            >
                                Clear
                            </Button>
                        </form>
                        {netTypes.length === 0 && (
                            <p className="text-sm text-ash-600">
                                No active Net Types are available to add.
                            </p>
                        )}
                        <section
                            aria-label="Worker qualifications"
                            className="grid gap-5 md:grid-cols-2 2xl:grid-cols-3"
                        >
                            {workers.data.map((worker) => (
                                <article
                                    key={worker.user_id}
                                    className="flex min-w-0 flex-col gap-5 rounded-xl border border-ash-200 bg-white p-5"
                                >
                                    <header className="flex min-w-0 items-center gap-3">
                                        <Avatar className="size-14 shrink-0">
                                            <AvatarImage
                                                src={
                                                    worker.profile_pic ??
                                                    undefined
                                                }
                                                alt={worker.name}
                                            />
                                            <AvatarFallback className="bg-brand-blue-light font-semibold text-brand-blue">
                                                {worker.name
                                                    .slice(0, 1)
                                                    .toUpperCase()}
                                            </AvatarFallback>
                                        </Avatar>
                                        <div className="min-w-0">
                                            <h2 className="font-semibold break-words text-brand-blue">
                                                {worker.name}
                                            </h2>
                                            <p className="mt-1 text-sm text-ash-500">
                                                {worker.employee_code}
                                            </p>
                                        </div>
                                    </header>
                                    <ul
                                        className="grid grid-cols-1 gap-2 sm:grid-cols-2 xl:grid-cols-3"
                                        aria-label={`Qualifications for ${worker.name}`}
                                    >
                                        {worker.qualifications.map((skill) => (
                                            <li
                                                key={skill.qualification_id}
                                                title={`${skill.type_name} — ${skill.weekly_capacity.toLocaleString()}/week`}
                                                className={
                                                    'min-w-0 truncate rounded-md border px-2 py-1.5 text-[11px] font-medium ' +
                                                    (skill.status ===
                                                    'qualified'
                                                        ? 'border-green-200 bg-green-50 text-green-700'
                                                        : 'border-brand-red/20 bg-brand-red-light text-brand-red')
                                                }
                                            >
                                                {skill.type_name} &mdash;{' '}
                                                {skill.weekly_capacity.toLocaleString()}
                                                /week
                                                <span className="sr-only">
                                                    ,{' '}
                                                    {skill.status ===
                                                    'qualified'
                                                        ? 'Qualified'
                                                        : 'Disqualified'}
                                                </span>
                                            </li>
                                        ))}
                                    </ul>
                                    {worker.qualifications.length === 0 && (
                                        <p className="text-sm text-ash-500">
                                            No qualifications added.
                                        </p>
                                    )}
                                    <div className="mt-auto flex flex-wrap gap-2 border-t border-ash-100 pt-4">
                                        <Button
                                            type="button"
                                            variant="outline"
                                            disabled={
                                                worker.qualifications.length ===
                                                0
                                            }
                                            onClick={() => open(worker, 'bulk')}
                                        >
                                            <Pencil
                                                aria-hidden="true"
                                                className="size-4"
                                            />{' '}
                                            Edit Qualifications
                                        </Button>
                                        <Button
                                            type="button"
                                            disabled={
                                                availableTypes(worker)
                                                    .length === 0
                                            }
                                            onClick={() => open(worker, 'add')}
                                        >
                                            <Plus
                                                aria-hidden="true"
                                                className="size-4"
                                            />{' '}
                                            Add Qualification
                                        </Button>
                                    </div>
                                </article>
                            ))}
                        </section>
                        {workers.data.length === 0 && (
                            <p className="py-10 text-center text-sm text-ash-500">
                                No fully verified Workers match your search in
                                this zone.
                            </p>
                        )}
                        <nav
                            aria-label="Worker pagination"
                            className="flex flex-wrap items-center justify-between gap-3 text-sm text-ash-500"
                        >
                            <p>
                                {workers.total} Workers &middot; Page{' '}
                                {workers.current_page} of {workers.last_page}
                            </p>
                            <div className="flex gap-2">
                                <Button
                                    variant="outline"
                                    disabled={!workers.prev_page_url}
                                    onClick={() =>
                                        workers.prev_page_url &&
                                        router.get(
                                            workers.prev_page_url,
                                            {},
                                            { preserveScroll: true },
                                        )
                                    }
                                >
                                    Previous
                                </Button>
                                <Button
                                    variant="outline"
                                    disabled={!workers.next_page_url}
                                    onClick={() =>
                                        workers.next_page_url &&
                                        router.get(
                                            workers.next_page_url,
                                            {},
                                            { preserveScroll: true },
                                        )
                                    }
                                >
                                    Next
                                </Button>
                            </div>
                        </nav>
                    </>
                ) : (
                    <p className="rounded-xl border border-ash-200 bg-white p-6 text-sm text-ash-600">
                        You do not currently have an assigned zone.
                    </p>
                )}
            </div>
            <Dialog
                open={editor !== null}
                onOpenChange={(open) => {
                    if (!open && !form.processing) setEditor(null);
                }}
            >
                <DialogContent className="application-shell max-h-[90dvh] grid-rows-[auto_minmax(0,1fr)] overflow-hidden rounded-2xl border border-ash-200 bg-white p-6 text-soft-black shadow-xl sm:max-w-2xl [&_input]:border-ash-300 [&_input]:bg-white [&_input]:text-soft-black [&_label]:text-soft-black [&>button]:text-ash-500">
                    <DialogHeader>
                        <DialogTitle className="pr-8 text-xl font-semibold text-brand-blue">
                            {editor?.mode === 'bulk'
                                ? 'Edit Qualifications'
                                : 'Add Qualification'}
                        </DialogTitle>
                        <DialogDescription className="text-ash-600">
                            {editor?.worker.name}
                        </DialogDescription>
                    </DialogHeader>
                    <form
                        onSubmit={submit}
                        className="application-nav-scroll min-h-0 space-y-4 overflow-y-auto px-1 py-1"
                    >
                        {editor?.mode === 'bulk' ? (
                            <>
                                {form.data.qualifications.map(
                                    (draft, index) => (
                                        <div
                                            key={draft.qualification_id}
                                            className="flex flex-wrap items-end gap-3 rounded-lg border border-ash-200 bg-ash-50 p-3"
                                        >
                                            <p className="min-w-32 flex-1 self-center text-sm font-medium text-brand-blue">
                                                {
                                                    editor.worker.qualifications.find(
                                                        (skill) =>
                                                            skill.qualification_id ===
                                                            draft.qualification_id,
                                                    )?.type_name
                                                }
                                            </p>
                                            <div className="w-28 space-y-1">
                                                <Label
                                                    htmlFor={`capacity-${draft.qualification_id}`}
                                                    className="text-xs"
                                                >
                                                    Capacity/week
                                                </Label>
                                                <Input
                                                    id={`capacity-${draft.qualification_id}`}
                                                    type="number"
                                                    min={1}
                                                    max={2147483647}
                                                    step={1}
                                                    required
                                                    value={
                                                        draft.weekly_capacity
                                                    }
                                                    disabled={form.processing}
                                                    onChange={(event) =>
                                                        updateDraft(index, {
                                                            weekly_capacity:
                                                                event.target
                                                                    .value,
                                                        })
                                                    }
                                                />
                                            </div>
                                            <button
                                                type="button"
                                                role="switch"
                                                aria-checked={
                                                    draft.status === 'qualified'
                                                }
                                                aria-label={`Qualified for ${editor.worker.qualifications.find((skill) => skill.qualification_id === draft.qualification_id)?.type_name}`}
                                                disabled={form.processing}
                                                onClick={() =>
                                                    updateDraft(index, {
                                                        status:
                                                            draft.status ===
                                                            'qualified'
                                                                ? 'disqualified'
                                                                : 'qualified',
                                                    })
                                                }
                                                className="flex min-h-11 items-center gap-2 rounded-md px-1 text-sm focus-visible:outline-2 focus-visible:outline-brand-blue"
                                            >
                                                <span
                                                    aria-hidden="true"
                                                    className={
                                                        'flex h-6 w-11 shrink-0 items-center rounded-full p-0.5 ' +
                                                        (draft.status ===
                                                        'qualified'
                                                            ? 'bg-green-700'
                                                            : 'bg-brand-red')
                                                    }
                                                >
                                                    <span
                                                        className={
                                                            'size-5 rounded-full bg-white shadow transition-transform ' +
                                                            (draft.status ===
                                                            'qualified'
                                                                ? 'translate-x-5'
                                                                : 'translate-x-0')
                                                        }
                                                    />
                                                </span>
                                                <span
                                                    className={
                                                        draft.status ===
                                                        'qualified'
                                                            ? 'text-green-700'
                                                            : 'text-brand-red'
                                                    }
                                                >
                                                    {draft.status ===
                                                    'qualified'
                                                        ? 'Qualified'
                                                        : 'Disqualified'}
                                                </span>
                                            </button>
                                        </div>
                                    ),
                                )}
                                <div className="flex items-center gap-2">
                                    <Checkbox
                                        id="confirm-qualification-edit"
                                        checked={form.data.confirmed}
                                        onCheckedChange={(checked) =>
                                            form.setData(
                                                'confirmed',
                                                checked === true,
                                            )
                                        }
                                        disabled={form.processing}
                                    />
                                    <Label
                                        htmlFor="confirm-qualification-edit"
                                        className="text-sm font-normal"
                                    >
                                        I confirm these qualification changes
                                    </Label>
                                </div>
                            </>
                        ) : (
                            <>
                                <div className="space-y-1">
                                    <Label htmlFor="qualification-net-type">
                                        Net Type
                                    </Label>
                                    <SearchOptions
                                        id="qualification-net-type"
                                        value={form.data.net_type_id}
                                        onChange={(value) =>
                                            form.setData('net_type_id', value)
                                        }
                                        placeholder="Select Net Type"
                                        options={
                                            editor
                                                ? availableTypes(
                                                      editor.worker,
                                                  ).map((type) => ({
                                                      value: type.net_type_id,
                                                      label: type.type_name,
                                                  }))
                                                : []
                                        }
                                    />
                                </div>
                                <div className="space-y-1">
                                    <Label htmlFor="weekly-capacity">
                                        Weekly Capacity
                                    </Label>
                                    <Input
                                        id="weekly-capacity"
                                        type="number"
                                        min={1}
                                        max={2147483647}
                                        step={1}
                                        required
                                        value={form.data.weekly_capacity}
                                        onChange={(event) =>
                                            form.setData(
                                                'weekly_capacity',
                                                event.target.value,
                                            )
                                        }
                                        disabled={form.processing}
                                    />
                                </div>
                            </>
                        )}
                        {Object.entries(form.errors).map(([field, error]) => (
                            <p
                                key={field}
                                role="alert"
                                className="text-sm text-brand-red"
                            >
                                {error}
                            </p>
                        ))}
                        <div className="flex justify-end gap-2 pt-2">
                            <Button
                                type="button"
                                variant="outline"
                                disabled={form.processing}
                                onClick={() => setEditor(null)}
                            >
                                Cancel
                            </Button>
                            <Button
                                type="submit"
                                disabled={
                                    form.processing ||
                                    (editor?.mode === 'bulk' &&
                                        !form.data.confirmed) ||
                                    (editor?.mode === 'add' &&
                                        !form.data.net_type_id)
                                }
                            >
                                {form.processing ? 'Saving...' : 'Save'}
                            </Button>
                        </div>
                    </form>
                </DialogContent>
            </Dialog>
        </>
    );
}
