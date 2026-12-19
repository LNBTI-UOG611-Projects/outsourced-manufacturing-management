import { useForm } from '@inertiajs/react';
import { KeyRound } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import SecurityController from '@/actions/App/Http/Controllers/Settings/SecurityController';
import InputError from '@/components/input-error';
import PasswordInput from '@/components/password-input';
import PasswordStrength, {
    isStrongPassword,
} from '@/components/password-strength';
import TwoFactorSettings, {
    type TwoFactorStatus,
} from '@/components/two-factor-settings';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogHeader,
    DialogTitle,
    DialogDescription,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';

export default function AccountSecurity({
    passwordRules,
    twoFactorStatus,
}: {
    passwordRules: string;
    twoFactorStatus: TwoFactorStatus | null;
}) {
    const [open, setOpen] = useState(false);
    const [confirmed, setConfirmed] = useState(false);
    const form = useForm({
        current_password: '',
        password: '',
        password_confirmation: '',
    });
    function close(value: boolean) {
        if (form.processing) return;
        setOpen(value);
        setConfirmed(false);
        form.reset();
        form.clearErrors();
    }
    function submit(event: FormEvent) {
        event.preventDefault();
        if (form.processing) return;
        if (!confirmed) {
            form.transform(({ current_password }) => ({ current_password }));
            form.post(SecurityController.verifyCurrentPassword.url(), {
                preserveScroll: true,
                onSuccess: () => setConfirmed(true),
                onError: () => form.reset('current_password'),
            });
            return;
        }
        if (
            !isStrongPassword(form.data.password) ||
            form.data.password !== form.data.password_confirmation
        )
            return;
        form.transform((data) => data);
        form.put(SecurityController.update.url(), {
            preserveScroll: true,
            onSuccess: () => {
                setOpen(false);
                setConfirmed(false);
                form.reset();
            },
            onError: (errors) => {
                if (errors.current_password) {
                    setConfirmed(false);
                    form.reset();
                } else form.reset('password', 'password_confirmation');
            },
        });
    }
    return (
        <div className="space-y-6">
            <Button type="button" onClick={() => close(true)}>
                <KeyRound aria-hidden="true" className="size-4" />
                Change password
            </Button>
            <Dialog open={open} onOpenChange={close}>
                <DialogContent className="application-shell max-h-[90dvh] grid-rows-[auto_minmax(0,1fr)] overflow-hidden rounded-2xl border-ash-200 bg-white p-6 text-soft-black sm:max-w-md [&>button]:text-ash-500">
                    <DialogHeader>
                        <DialogTitle className="pr-8 text-xl text-brand-blue">
                            Change password
                        </DialogTitle>
                        <DialogDescription className="sr-only">
                            {confirmed
                                ? 'Choose your new password'
                                : 'Verify your current password'}
                        </DialogDescription>
                    </DialogHeader>
                    <form
                        onSubmit={submit}
                        className="account-dialog-scroll min-h-0 space-y-4 overflow-y-auto p-1"
                    >
                        {!confirmed ? (
                            <div className="space-y-2">
                                <Label htmlFor="change-current-password">
                                    Current password
                                </Label>
                                <PasswordInput
                                    id="change-current-password"
                                    autoFocus
                                    autoComplete="current-password"
                                    required
                                    value={form.data.current_password}
                                    onChange={(event) =>
                                        form.setData(
                                            'current_password',
                                            event.target.value,
                                        )
                                    }
                                    className="border-ash-300 bg-white text-soft-black"
                                />
                                <InputError
                                    message={form.errors.current_password}
                                    className="text-brand-red"
                                />
                            </div>
                        ) : (
                            <>
                                <div className="space-y-2">
                                    <Label htmlFor="change-new-password">
                                        New password
                                    </Label>
                                    <PasswordInput
                                        id="change-new-password"
                                        autoFocus
                                        autoComplete="new-password"
                                        required
                                        passwordrules={passwordRules}
                                        value={form.data.password}
                                        onChange={(event) =>
                                            form.setData(
                                                'password',
                                                event.target.value,
                                            )
                                        }
                                        className="border-ash-300 bg-white text-soft-black"
                                    />
                                    <PasswordStrength
                                        value={form.data.password}
                                    />
                                    <InputError
                                        message={form.errors.password}
                                        className="text-brand-red"
                                    />
                                </div>
                                <div className="space-y-2">
                                    <Label htmlFor="change-confirm-password">
                                        Confirm password
                                    </Label>
                                    <PasswordInput
                                        id="change-confirm-password"
                                        autoComplete="new-password"
                                        required
                                        value={form.data.password_confirmation}
                                        onChange={(event) =>
                                            form.setData(
                                                'password_confirmation',
                                                event.target.value,
                                            )
                                        }
                                        className="border-ash-300 bg-white text-soft-black"
                                    />
                                    <InputError
                                        message={
                                            form.errors.password_confirmation
                                        }
                                        className="text-brand-red"
                                    />
                                </div>
                            </>
                        )}
                        <div className="flex justify-end gap-2 pt-2">
                            <Button
                                type="button"
                                variant="outline"
                                className="border-brand-blue text-brand-blue"
                                disabled={form.processing}
                                onClick={() => close(false)}
                            >
                                Cancel
                            </Button>
                            <Button
                                type="submit"
                                disabled={
                                    form.processing ||
                                    (confirmed
                                        ? !isStrongPassword(
                                              form.data.password,
                                          ) ||
                                          form.data.password !==
                                              form.data.password_confirmation
                                        : !form.data.current_password)
                                }
                                data-test="update-password-button"
                            >
                                {form.processing
                                    ? 'Checking...'
                                    : confirmed
                                      ? 'Save password'
                                      : 'Continue'}
                            </Button>
                        </div>
                    </form>
                </DialogContent>
            </Dialog>
            {twoFactorStatus !== null && (
                <TwoFactorSettings initialStatus={twoFactorStatus} />
            )}
        </div>
    );
}
