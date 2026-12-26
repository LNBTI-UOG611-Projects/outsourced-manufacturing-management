import { Form, Link } from '@inertiajs/react';
import ProfileController from '@/actions/App/Http/Controllers/Settings/ProfileController';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Dialog,
    DialogContent,
    DialogHeader,
    DialogTitle,
    DialogDescription,
} from '@/components/ui/dialog';
import { send } from '@/routes/verification';
import type { User } from '@/types/auth';
import type { ProfileData } from '@/types/profile';

export default function ProfilePersonalEditor({
    user,
    staff,
    worker,
    driver,
    mustVerifyEmail,
    status,
    open,
    onOpenChange,
}: Pick<
    ProfileData,
    'staff' | 'worker' | 'driver' | 'mustVerifyEmail' | 'status'
> & {
    user: User;
    open: boolean;
    onOpenChange: (open: boolean) => void;
}) {
    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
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
                        onSuccess={() => onOpenChange(false)}
                    >
                        {({ processing, errors }) => (
                            <>
                                <div className="grid gap-2">
                                    <Label htmlFor="name">Name</Label>

                                    <Input
                                        id="name"
                                        className="mt-1 block w-full"
                                        defaultValue={user.name}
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
                                    <Label htmlFor="email">Email address</Label>

                                    <Input
                                        id="email"
                                        type="email"
                                        className="mt-1 block w-full"
                                        defaultValue={user.email}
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
                                    user.email_verified_at === null && (
                                        <div>
                                            <p className="-mt-4 text-sm text-muted-foreground">
                                                Your email address is
                                                unverified.{' '}
                                                <Link
                                                    href={send()}
                                                    as="button"
                                                    className="text-foreground underline decoration-neutral-300 underline-offset-4 transition-colors duration-300 ease-out hover:decoration-current! dark:decoration-neutral-500"
                                                >
                                                    Click here to re-send the
                                                    verification email.
                                                </Link>
                                            </p>

                                            {status ===
                                                'verification-link-sent' && (
                                                <div className="mt-2 text-sm font-medium text-green-600">
                                                    A new verification link has
                                                    been sent to your email
                                                    address.
                                                </div>
                                            )}
                                        </div>
                                    )}

                                {staff && (
                                    <div className="space-y-4">
                                        <p className="text-sm text-ash-600">
                                            Employee code: {staff.employee_code}
                                        </p>
                                        {(['contact_no', 'nic'] as const).map(
                                            (field) => (
                                                <div
                                                    key={field}
                                                    className="space-y-2"
                                                >
                                                    <Label htmlFor={field}>
                                                        {field === 'contact_no'
                                                            ? 'Contact number'
                                                            : 'NIC'}
                                                    </Label>
                                                    <Input
                                                        id={field}
                                                        name={field}
                                                        defaultValue={
                                                            staff[field] ?? ''
                                                        }
                                                        maxLength={40}
                                                    />
                                                    <InputError
                                                        message={errors[field]}
                                                    />
                                                </div>
                                            ),
                                        )}
                                        {driver && (
                                            <div className="space-y-3">
                                                <p className="text-sm text-ash-600">
                                                    Assigned zone:{' '}
                                                    {driver.zone_name}
                                                </p>
                                                <Label htmlFor="licence_no">
                                                    Driving licence number
                                                </Label>
                                                <Input
                                                    id="licence_no"
                                                    name="licence_no"
                                                    maxLength={100}
                                                    defaultValue={
                                                        driver.licence_no ?? ''
                                                    }
                                                />
                                                <InputError
                                                    message={errors.licence_no}
                                                />
                                            </div>
                                        )}
                                        {worker && (
                                            <div className="space-y-2">
                                                <Label htmlFor="address">
                                                    Manufacturing address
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
                                                    message={errors.address}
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
                                        onClick={() => onOpenChange(false)}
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
    );
}
