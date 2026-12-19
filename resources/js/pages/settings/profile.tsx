import AccountSecurity from '@/components/account-security';
import type { TwoFactorStatus } from '@/components/two-factor-settings';
import ProfileVerification, {
    type WorkerProfile,
} from '@/components/profile-verification';
import { Form, Head, usePage } from '@inertiajs/react';
import { Link } from '@inertiajs/react';
import ProfileController from '@/actions/App/Http/Controllers/Settings/ProfileController';
import { useState } from 'react';
import { Pencil } from 'lucide-react';
import {
    Dialog,
    DialogContent,
    DialogHeader,
    DialogTitle,
    DialogDescription,
} from '@/components/ui/dialog';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { edit } from '@/routes/profile';
import type { Auth } from '@/types';
import { send } from '@/routes/verification';

type PageProps = {
    auth: Auth;
};

export default function Profile({
    mustVerifyEmail,
    status,
    staff,
    worker,
    driver,
    hasPhoto,
    passwordEstablished,
    passwordRules,
    twoFactorStatus,
}: {
    mustVerifyEmail: boolean;
    status?: string;
    staff: {
        employee_code: string;
        contact_no: string | null;
        nic: string | null;
    } | null;
    worker: WorkerProfile | null;
    driver: { licence_no: string | null; zone_name: string } | null;
    hasPhoto: boolean;
    passwordEstablished: boolean;
    passwordRules: string;
    twoFactorStatus: TwoFactorStatus | null;
}) {
    const [editing, setEditing] = useState(false);
    const { auth } = usePage<PageProps>().props;

    return (
        <>
            <Head title="Profile settings" />

            <h1 className="sr-only">Profile settings</h1>

            <div className="space-y-6">
                <ProfileVerification
                    name={auth.user.name}
                    role={
                        {
                            manager: 'Manager',
                            supervisor: 'Supervisor',
                            delivery_staff: 'Delivery Staff',
                            outside_worker: 'Outside Worker',
                            admin: 'Admin',
                        }[auth.user.role]
                    }
                    section="photo"
                    hasPhoto={hasPhoto}
                    worker={worker}
                    canEdit={Boolean(
                        auth.user.email_verified_at && passwordEstablished,
                    )}
                />
                <section className="border-t border-ash-200 pt-6">
                    <div className="mb-5 flex justify-end">
                        <Button type="button" onClick={() => setEditing(true)}>
                            <Pencil aria-hidden="true" className="size-4" />
                            Edit
                        </Button>
                    </div>
                    <dl className="grid grid-cols-1 gap-x-8 gap-y-6 sm:grid-cols-2">
                        {[
                            ['Email address', auth.user.email],
                            [
                                'Employee code',
                                staff?.employee_code ?? 'Not required',
                            ],
                            [
                                'Contact number',
                                staff?.contact_no ?? 'Not provided',
                            ],
                            ['NIC', staff?.nic ?? 'Not provided'],
                            ...(driver
                                ? [
                                      ['Assigned zone', driver.zone_name],
                                      [
                                          'Driving licence',
                                          driver.licence_no ?? 'Not provided',
                                      ],
                                  ]
                                : []),
                            ...(worker
                                ? [
                                      ['Assigned zone', worker.zone_name],
                                      ['Manufacturing address', worker.address],
                                  ]
                                : []),
                        ].map(([label, value]) => (
                            <div key={label} className="min-w-0 space-y-1">
                                <dt className="text-sm text-ash-500">
                                    {label}
                                </dt>
                                <dd className="text-base font-medium break-words text-soft-black">
                                    {value}
                                </dd>
                            </div>
                        ))}
                    </dl>
                </section>
                <Dialog open={editing} onOpenChange={setEditing}>
                    <DialogContent className="application-shell max-h-[90dvh] grid-rows-[auto_minmax(0,1fr)] overflow-hidden rounded-2xl border border-ash-200 bg-white p-6 text-soft-black shadow-xl selection:bg-brand-blue-light selection:text-brand-blue sm:max-w-xl [&_input]:border-ash-300 [&_input]:bg-white [&_input]:text-soft-black [&_input]:placeholder:text-ash-500 [&_input]:focus-visible:border-brand-blue [&_input]:focus-visible:ring-brand-blue/20 [&_label]:text-soft-black [&>button]:text-ash-500 [&>button]:hover:text-brand-blue">
                        <DialogHeader>
                            <DialogTitle className="pr-8 text-xl font-semibold text-brand-blue">
                                Edit personal details
                            </DialogTitle>
                            <DialogDescription className="sr-only">
                                Update your personal information
                            </DialogDescription>
                        </DialogHeader>
                        <div className="account-dialog-scroll min-h-0 overflow-y-auto px-1 py-1">
                            <Form
                                {...ProfileController.update.form()}
                                options={{
                                    preserveScroll: true,
                                }}
                                className="space-y-6"
                                onSuccess={() => setEditing(false)}
                            >
                                {({ processing, errors }) => (
                                    <>
                                        <div className="grid gap-2">
                                            <Label htmlFor="name">Name</Label>

                                            <Input
                                                id="name"
                                                className="mt-1 block w-full"
                                                defaultValue={auth.user.name}
                                                name="name"
                                                required
                                                autoComplete="name"
                                                placeholder="Full name"
                                            />

                                            <InputError
                                                className="mt-2"
                                                message={errors.name}
                                            />
                                        </div>

                                        <div className="grid gap-2">
                                            <Label htmlFor="email">
                                                Email address
                                            </Label>

                                            <Input
                                                id="email"
                                                type="email"
                                                className="mt-1 block w-full"
                                                defaultValue={auth.user.email}
                                                name="email"
                                                required
                                                autoComplete="username"
                                                placeholder="Email address"
                                            />

                                            <InputError
                                                className="mt-2"
                                                message={errors.email}
                                            />
                                        </div>

                                        {mustVerifyEmail &&
                                            auth.user.email_verified_at ===
                                                null && (
                                                <div>
                                                    <p className="-mt-4 text-sm text-muted-foreground">
                                                        Your email address is
                                                        unverified.{' '}
                                                        <Link
                                                            href={send()}
                                                            as="button"
                                                            className="text-foreground underline decoration-neutral-300 underline-offset-4 transition-colors duration-300 ease-out hover:decoration-current! dark:decoration-neutral-500"
                                                        >
                                                            Click here to
                                                            re-send the
                                                            verification email.
                                                        </Link>
                                                    </p>

                                                    {status ===
                                                        'verification-link-sent' && (
                                                        <div className="mt-2 text-sm font-medium text-green-600">
                                                            A new verification
                                                            link has been sent
                                                            to your email
                                                            address.
                                                        </div>
                                                    )}
                                                </div>
                                            )}

                                        {staff && (
                                            <div className="space-y-4">
                                                <p className="text-sm text-ash-600">
                                                    Employee code:{' '}
                                                    {staff.employee_code}
                                                </p>
                                                {(
                                                    [
                                                        'contact_no',
                                                        'nic',
                                                    ] as const
                                                ).map((field) => (
                                                    <div
                                                        key={field}
                                                        className="space-y-2"
                                                    >
                                                        <Label htmlFor={field}>
                                                            {field ===
                                                            'contact_no'
                                                                ? 'Contact number'
                                                                : 'NIC'}
                                                        </Label>
                                                        <Input
                                                            id={field}
                                                            name={field}
                                                            defaultValue={
                                                                staff[field] ??
                                                                ''
                                                            }
                                                            maxLength={40}
                                                        />
                                                        <InputError
                                                            message={
                                                                errors[field]
                                                            }
                                                        />
                                                    </div>
                                                ))}
                                                {driver && (
                                                    <div className="space-y-3">
                                                        <p className="text-sm text-ash-600">
                                                            Assigned zone:{' '}
                                                            {driver.zone_name}
                                                        </p>
                                                        <Label htmlFor="licence_no">
                                                            Driving licence
                                                            number
                                                        </Label>
                                                        <Input
                                                            id="licence_no"
                                                            name="licence_no"
                                                            maxLength={100}
                                                            defaultValue={
                                                                driver.licence_no ??
                                                                ''
                                                            }
                                                        />
                                                        <InputError
                                                            message={
                                                                errors.licence_no
                                                            }
                                                        />
                                                    </div>
                                                )}
                                                {worker && (
                                                    <div className="space-y-2">
                                                        <Label htmlFor="address">
                                                            Manufacturing
                                                            address
                                                        </Label>
                                                        <Input
                                                            id="address"
                                                            name="address"
                                                            defaultValue={
                                                                worker.address
                                                            }
                                                            required
                                                            maxLength={2000}
                                                        />
                                                        <InputError
                                                            message={
                                                                errors.address
                                                            }
                                                        />
                                                    </div>
                                                )}
                                            </div>
                                        )}
                                        <div className="flex items-center justify-end gap-3">
                                            <Button
                                                type="button"
                                                variant="outline"
                                                className="border-brand-blue bg-white text-brand-blue hover:bg-brand-blue-light hover:text-brand-blue"
                                                onClick={() =>
                                                    setEditing(false)
                                                }
                                                disabled={processing}
                                            >
                                                Cancel
                                            </Button>
                                            <Button
                                                className="bg-brand-blue text-white hover:bg-brand-blue-hover"
                                                disabled={processing}
                                                data-test="update-profile-button"
                                            >
                                                Save
                                            </Button>
                                        </div>
                                    </>
                                )}
                            </Form>
                        </div>
                    </DialogContent>
                </Dialog>

                {worker && (
                    <ProfileVerification
                        section="location"
                        hasPhoto={hasPhoto}
                        worker={worker}
                        canEdit={Boolean(
                            auth.user.email_verified_at && passwordEstablished,
                        )}
                    />
                )}
                {auth.user.email_verified_at && (
                    <section
                        id="security"
                        className="border-t border-ash-200 pt-6"
                    >
                        <h2 className="mb-5 text-lg font-semibold text-brand-blue">
                            Security
                        </h2>
                        <AccountSecurity
                            passwordRules={passwordRules}
                            twoFactorStatus={twoFactorStatus}
                        />
                    </section>
                )}
            </div>
        </>
    );
}

Profile.layout = {
    breadcrumbs: [
        {
            title: 'Profile settings',
            href: edit(),
        },
    ],
};
