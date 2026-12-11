import { Head, useForm } from '@inertiajs/react';
import { MapPin, Pencil, Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import zonesRoutes from '@/routes/admin/zones';

interface Zone {
    zone_id: string;
    zone_name: string;
    delivery_day: number;
}

const DAYS: Record<number, string> = {
    1: 'Monday',
    2: 'Tuesday',
    3: 'Wednesday',
    4: 'Thursday',
    5: 'Friday',
    6: 'Saturday',
    7: 'Sunday',
};

export default function ZonesPage({ zones }: { zones: Zone[] }) {
    const [createOpen, setCreateOpen] = useState(false);
    const [editingZone, setEditingZone] = useState<Zone | null>(null);
    const [deletingZone, setDeletingZone] = useState<Zone | null>(null);

    const createForm = useForm({
        zone_name: '',
        delivery_day: '1',
    });

    const editForm = useForm({
        zone_name: '',
        delivery_day: '1',
    });

    const deleteForm = useForm({});

    const handleCreate = (e: React.FormEvent) => {
        e.preventDefault();
        createForm.post(zonesRoutes.store.url(), {
            preserveScroll: true,
            onSuccess: () => {
                createForm.reset();
                setCreateOpen(false);
            },
        });
    };

    const openEdit = (zone: Zone) => {
        setEditingZone(zone);
        editForm.setData({
            zone_name: zone.zone_name,
            delivery_day: String(zone.delivery_day),
        });
        editForm.clearErrors();
    };

    const handleUpdate = (e: React.FormEvent) => {
        e.preventDefault();
        if (!editingZone) return;

        editForm.put(zonesRoutes.update.url(editingZone.zone_id), {
            preserveScroll: true,
            onSuccess: () => {
                setEditingZone(null);
            },
        });
    };

    const handleDelete = () => {
        if (!deletingZone) return;

        deleteForm.delete(zonesRoutes.destroy.url(deletingZone.zone_id), {
            preserveScroll: true,
            onSuccess: () => {
                setDeletingZone(null);
            },
        });
    };

    return (
        <>
            <Head title="Zones" />

            <header className="mb-8 flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                <div className="space-y-2">
                    <h1 className="text-2xl font-semibold tracking-tight md:text-3xl">
                        Zones
                    </h1>
                    <p className="max-w-2xl text-sm leading-relaxed text-muted-foreground">
                        Manage regional delivery zones and their weekly scheduled
                        delivery days.
                    </p>
                </div>

                <Button onClick={() => setCreateOpen(true)}>
                    <Plus className="mr-2 size-4" />
                    Add Zone
                </Button>
            </header>

            {zones.length === 0 ? (
                <section className="flex min-h-64 flex-col items-center justify-center rounded-xl border border-border bg-background px-6 py-12 text-center">
                    <div className="mb-4 flex size-12 items-center justify-center rounded-lg bg-muted text-muted-foreground">
                        <MapPin aria-hidden="true" className="size-6" />
                    </div>
                    <h2 className="text-base font-semibold">No zones configured</h2>
                    <p className="mt-2 max-w-sm text-sm leading-relaxed text-muted-foreground">
                        Create your first delivery zone to assign weekly delivery
                        schedules.
                    </p>
                    <Button
                        className="mt-6"
                        onClick={() => setCreateOpen(true)}
                    >
                        <Plus className="mr-2 size-4" />
                        Add Zone
                    </Button>
                </section>
            ) : (
                <div className="overflow-hidden rounded-xl border border-border bg-background">
                    <table className="w-full text-left text-sm">
                        <thead className="border-b border-border bg-muted/50 text-xs font-medium uppercase text-muted-foreground">
                            <tr>
                                <th className="px-6 py-3.5">Zone Name</th>
                                <th className="px-6 py-3.5">Delivery Day</th>
                                <th className="px-6 py-3.5 text-right">
                                    Actions
                                </th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-border">
                            {zones.map((zone) => (
                                <tr
                                    key={zone.zone_id}
                                    className="transition-colors hover:bg-muted/30"
                                >
                                    <td className="px-6 py-4 font-medium">
                                        {zone.zone_name}
                                    </td>
                                    <td className="px-6 py-4">
                                        <Badge variant="secondary">
                                            {DAYS[zone.delivery_day] ??
                                                Day }
                                        </Badge>
                                    </td>
                                    <td className="px-6 py-4 text-right">
                                        <div className="inline-flex items-center gap-2">
                                            <Button
                                                variant="ghost"
                                                size="sm"
                                                onClick={() => openEdit(zone)}
                                            >
                                                <Pencil className="mr-1.5 size-3.5" />
                                                Edit
                                            </Button>
                                            <Button
                                                variant="ghost"
                                                size="sm"
                                                className="text-destructive hover:text-destructive"
                                                onClick={() =>
                                                    setDeletingZone(zone)
                                                }
                                            >
                                                <Trash2 className="mr-1.5 size-3.5" />
                                                Delete
                                            </Button>
                                        </div>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}

            {/* Create Dialog */}
            <Dialog open={createOpen} onOpenChange={setCreateOpen}>
                <DialogContent>
                    <form onSubmit={handleCreate}>
                        <DialogHeader>
                            <DialogTitle>Add Delivery Zone</DialogTitle>
                            <DialogDescription>
                                Create a new delivery zone and assign its weekly
                                delivery day.
                            </DialogDescription>
                        </DialogHeader>

                        <div className="my-6 space-y-4">
                            <div className="space-y-2">
                                <Label htmlFor="create-zone-name">
                                    Zone Name
                                </Label>
                                <Input
                                    id="create-zone-name"
                                    value={createForm.data.zone_name}
                                    onChange={(e) =>
                                        createForm.setData(
                                            'zone_name',
                                            e.target.value,
                                        )
                                    }
                                    placeholder="e.g. Western Province - North"
                                    required
                                />
                                <InputError
                                    message={createForm.errors.zone_name}
                                />
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="create-delivery-day">
                                    Delivery Day
                                </Label>
                                <Select
                                    value={createForm.data.delivery_day}
                                    onValueChange={(value) =>
                                        createForm.setData(
                                            'delivery_day',
                                            value,
                                        )
                                    }
                                >
                                    <SelectTrigger id="create-delivery-day">
                                        <SelectValue placeholder="Select a day" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {Object.entries(DAYS).map(
                                            ([num, label]) => (
                                                <SelectItem
                                                    key={num}
                                                    value={num}
                                                >
                                                    {label}
                                                </SelectItem>
                                            ),
                                        )}
                                    </SelectContent>
                                </Select>
                                <InputError
                                    message={createForm.errors.delivery_day}
                                />
                            </div>
                        </div>

                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setCreateOpen(false)}
                            >
                                Cancel
                            </Button>
                            <Button
                                type="submit"
                                disabled={createForm.processing}
                            >
                                Save Zone
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Edit Dialog */}
            <Dialog
                open={editingZone !== null}
                onOpenChange={(open) => !open && setEditingZone(null)}
            >
                <DialogContent>
                    <form onSubmit={handleUpdate}>
                        <DialogHeader>
                            <DialogTitle>Edit Delivery Zone</DialogTitle>
                            <DialogDescription>
                                Update the zone name or weekly delivery day.
                            </DialogDescription>
                        </DialogHeader>

                        <div className="my-6 space-y-4">
                            <div className="space-y-2">
                                <Label htmlFor="edit-zone-name">
                                    Zone Name
                                </Label>
                                <Input
                                    id="edit-zone-name"
                                    value={editForm.data.zone_name}
                                    onChange={(e) =>
                                        editForm.setData(
                                            'zone_name',
                                            e.target.value,
                                        )
                                    }
                                    required
                                />
                                <InputError
                                    message={editForm.errors.zone_name}
                                />
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="edit-delivery-day">
                                    Delivery Day
                                </Label>
                                <Select
                                    value={editForm.data.delivery_day}
                                    onValueChange={(value) =>
                                        editForm.setData('delivery_day', value)
                                    }
                                >
                                    <SelectTrigger id="edit-delivery-day">
                                        <SelectValue placeholder="Select a day" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {Object.entries(DAYS).map(
                                            ([num, label]) => (
                                                <SelectItem
                                                    key={num}
                                                    value={num}
                                                >
                                                    {label}
                                                </SelectItem>
                                            ),
                                        )}
                                    </SelectContent>
                                </Select>
                                <InputError
                                    message={editForm.errors.delivery_day}
                                />
                            </div>
                        </div>

                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setEditingZone(null)}
                            >
                                Cancel
                            </Button>
                            <Button
                                type="submit"
                                disabled={editForm.processing}
                            >
                                Update Zone
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Delete Confirmation Dialog */}
            <Dialog
                open={deletingZone !== null}
                onOpenChange={(open) => !open && setDeletingZone(null)}
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Delete Zone</DialogTitle>
                        <DialogDescription>
                            Are you sure you want to delete{' '}
                            <span className="font-medium text-foreground">
                                {deletingZone?.zone_name}
                            </span>
                            ? This action cannot be undone.
                        </DialogDescription>
                    </DialogHeader>

                    <DialogFooter className="mt-4">
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => setDeletingZone(null)}
                        >
                            Cancel
                        </Button>
                        <Button
                            type="button"
                            variant="destructive"
                            disabled={deleteForm.processing}
                            onClick={handleDelete}
                        >
                            Delete Zone
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}