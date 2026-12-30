import { useRef, useState } from 'react';
import { useForm } from '@inertiajs/react';
import ZoneController from '@/actions/App/Http/Controllers/Manager/ZoneController';
import AccountPanel from '@/components/accounts/account-panel';
import SearchOptions from '@/components/accounts/search-options';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Checkbox } from '@/components/ui/checkbox';

type Zone = { zone_id: string; zone_name: string };

export async function saveZonePlan({
    saved,
    create,
    assign,
    onCreated,
}: {
    saved: Zone | null;
    create: () => Promise<Zone>;
    assign?: (zone: Zone) => Promise<void>;
    onCreated: (zone: Zone) => void;
}): Promise<Zone> {
    const zone = saved ?? (await create());
    onCreated(zone);
    if (assign) await assign(zone);
    return zone;
}

export default function CreateZonePanel({
    today,
    supervisors,
    onClose,
    onComplete,
}: {
    today: string;
    supervisors: { user_id: string; name: string; email: string }[];
    onClose: () => void;
    onComplete: () => void;
}) {
    const [step, setStep] = useState(1);
    const [saved, setSaved] = useState<Zone | null>(null);
    const [busy, setBusy] = useState(false);
    const [message, setMessage] = useState('');
    const [unknown, setUnknown] = useState(false);
    const working = useRef(false);
    const savedZone = useRef<Zone | null>(null);
    const zone = useForm({ zone_name: '' });
    const assignment = useForm({
        supervisor_id: '',
        effective_from: today,
        effective_to: '',
        confirmed: false,
    });

    async function save(skip: boolean) {
        if (working.current || unknown) return;
        working.current = true;
        setBusy(true);
        setMessage('');
        try {
            await saveZonePlan({
                saved: savedZone.current,
                create: () =>
                    new Promise<Zone>((resolve, reject) => {
                        let result: Zone | null = null;
                        let invalid = false;
                        zone.post(ZoneController.store.url(), {
                            preserveScroll: true,
                            onSuccess: (page) => {
                                const candidate = page.props
                                    .createdZone as Zone | null;
                                if (candidate?.zone_id) result = candidate;
                            },
                            onError: () => {
                                invalid = true;
                                setStep(1);
                            },
                            onFinish: () => {
                                if (result) resolve(result);
                                else {
                                    if (!invalid) setUnknown(true);
                                    reject(
                                        new Error(
                                            invalid
                                                ? 'Check the Zone Name and try again.'
                                                : 'Creation could not be confirmed. Close and review the zone list before trying again.',
                                        ),
                                    );
                                }
                            },
                        });
                    }),
                onCreated: (created) => {
                    savedZone.current = created;
                    setSaved(created);
                },
                assign: skip
                    ? undefined
                    : (created) =>
                          new Promise<void>((resolve, reject) => {
                              let success = false;
                              let invalid = false;
                              assignment.post(
                                  ZoneController.assign.url(created.zone_id),
                                  {
                                      preserveScroll: true,
                                      onSuccess: () => {
                                          success = true;
                                      },
                                      onError: () => {
                                          invalid = true;
                                      },
                                      onFinish: () => {
                                          if (success) {
                                              resolve();
                                              return;
                                          }
                                          if (!invalid) setUnknown(true);
                                          reject(
                                              new Error(
                                                  invalid
                                                      ? 'Zone created, but Supervisor assignment failed. Review the errors and retry assignment, or keep the zone Unassigned.'
                                                      : 'Zone created. Assignment outcome could not be confirmed. Close and review its Assignment History before retrying.',
                                              ),
                                          );
                                      },
                                  },
                              );
                          }),
            });
            onComplete();
        } catch (error) {
            setMessage(
                error instanceof Error
                    ? error.message
                    : 'Unable to finish. Review the zone before retrying.',
            );
        } finally {
            working.current = false;
            setBusy(false);
        }
    }

    return (
        <AccountPanel
            open
            onOpenChange={(open) => {
                if (!open && !busy) onClose();
            }}
            title="Create Zone"
            description="Enter zone details and optionally assign a Supervisor."
            formId="create-zone-wizard"
            onSubmit={(event) => {
                event.preventDefault();
                if (step === 1) {
                    if (!zone.data.zone_name.trim()) {
                        zone.setError('zone_name', 'Enter a Zone Name.');
                        return;
                    }
                    zone.clearErrors('zone_name');
                    setStep(2);
                } else void save(!assignment.data.supervisor_id);
            }}
            header={
                <div
                    className="flex flex-wrap items-center gap-3"
                    aria-label="Create Zone steps"
                >
                    {[1, 2].map((value) => (
                        <div key={value} className="flex items-center gap-3">
                            {value === 2 && (
                                <span className="h-px w-8 bg-ash-200" />
                            )}
                            <span
                                aria-current={
                                    step === value ? 'step' : undefined
                                }
                                className={`flex size-9 items-center justify-center rounded-md text-sm font-semibold ${step === value ? 'bg-brand-blue text-white' : 'bg-ash-100 text-ash-500'}`}
                            >
                                {value}
                            </span>
                            <span className="text-xs font-medium sm:text-sm">
                                {value === 1
                                    ? 'Zone Details'
                                    : 'Assign Supervisor'}
                            </span>
                        </div>
                    ))}
                </div>
            }
            footer={
                <>
                    <Button
                        type="button"
                        variant="outline"
                        disabled={busy}
                        onClick={onClose}
                    >
                        Cancel
                    </Button>
                    {step === 2 && (
                        <Button
                            type="button"
                            variant="outline"
                            disabled={busy || !!saved}
                            onClick={() => setStep(1)}
                        >
                            Back
                        </Button>
                    )}
                    {step === 1 ? (
                        <Button
                            form="create-zone-wizard"
                            type="submit"
                            disabled={busy || unknown}
                        >
                            Next
                        </Button>
                    ) : (
                        <>
                            <Button
                                type="button"
                                variant="outline"
                                disabled={busy || unknown}
                                onClick={() => void save(true)}
                            >
                                {saved
                                    ? 'Keep Unassigned'
                                    : 'Skip & Create Zone'}
                            </Button>
                            <Button
                                form="create-zone-wizard"
                                type="submit"
                                disabled={
                                    busy ||
                                    unknown ||
                                    !assignment.data.supervisor_id ||
                                    !assignment.data.effective_to ||
                                    !assignment.data.confirmed
                                }
                            >
                                {busy
                                    ? 'Saving…'
                                    : saved
                                      ? 'Retry Assignment'
                                      : 'Create Zone'}
                            </Button>
                        </>
                    )}
                </>
            }
        >
            {message && (
                <p
                    role="alert"
                    className="rounded-lg bg-brand-red-light p-3 text-sm text-brand-red"
                >
                    {message}
                </p>
            )}
            {step === 1 ? (
                <div className="space-y-1">
                    <Label htmlFor="new-zone-name">Zone Name</Label>
                    <Input
                        id="new-zone-name"
                        autoFocus
                        required
                        maxLength={160}
                        value={zone.data.zone_name}
                        onChange={(event) =>
                            zone.setData('zone_name', event.target.value)
                        }
                    />
                    <p className="text-sm text-brand-red">
                        {zone.errors.zone_name}
                    </p>
                </div>
            ) : (
                <div className="space-y-4">
                    <p className="font-semibold text-brand-blue">
                        {zone.data.zone_name}
                    </p>
                    <div className="space-y-1">
                        <Label htmlFor="new-zone-supervisor">
                            Supervisor (optional)
                        </Label>
                        <SearchOptions
                            id="new-zone-supervisor"
                            value={assignment.data.supervisor_id}
                            placeholder="Skip for Now"
                            options={[
                                { value: '', label: 'Skip for Now' },
                                ...supervisors.map((person) => ({
                                    value: person.user_id,
                                    label: `${person.name} — ${person.email}`,
                                })),
                            ]}
                            onChange={(value) =>
                                assignment.setData('supervisor_id', value)
                            }
                        />
                    </div>
                    {supervisors.length === 0 && (
                        <p className="text-sm text-ash-600">
                            No eligible, unassigned Supervisors are available.
                        </p>
                    )}
                    {assignment.data.supervisor_id && (
                        <>
                            <div className="grid grid-cols-2 gap-3">
                                <div className="space-y-1">
                                    <Label htmlFor="new-zone-start">
                                        Effective from
                                    </Label>
                                    <Input
                                        id="new-zone-start"
                                        type="date"
                                        readOnly
                                        value={assignment.data.effective_from}
                                    />
                                </div>
                                <div className="space-y-1">
                                    <Label htmlFor="new-zone-end">
                                        Effective to
                                    </Label>
                                    <Input
                                        id="new-zone-end"
                                        type="date"
                                        required
                                        min={assignment.data.effective_from}
                                        value={assignment.data.effective_to}
                                        onChange={(event) =>
                                            assignment.setData(
                                                'effective_to',
                                                event.target.value,
                                            )
                                        }
                                    />
                                </div>
                            </div>
                            <label className="flex items-center gap-2 text-sm">
                                <Checkbox
                                    checked={assignment.data.confirmed}
                                    onCheckedChange={(value) =>
                                        assignment.setData(
                                            'confirmed',
                                            value === true,
                                        )
                                    }
                                />
                                I confirm this Supervisor assignment
                            </label>
                        </>
                    )}
                    {Object.entries(assignment.errors).map(([key, value]) => (
                        <p key={key} className="text-sm text-brand-red">
                            {value}
                        </p>
                    ))}
                </div>
            )}
        </AccountPanel>
    );
}
