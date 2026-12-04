import { Form } from '@inertiajs/react';
import { ArrowRight, LoaderCircle, X } from 'lucide-react';
import { useEffect, useRef } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { email } from '@/routes/password';

type Props = {
    onClose: () => void;
};

const fieldClass =
    'h-12 rounded-lg border-ash-300 bg-white px-4 text-base text-soft-black shadow-none transition-colors placeholder:text-ash-500 hover:border-ash-400 focus-visible:border-brand-blue focus-visible:ring-2 focus-visible:ring-brand-blue/15 aria-invalid:border-brand-red aria-invalid:ring-brand-red/15 md:text-base dark:bg-white';

export default function ForgotPasswordDialog({ onClose }: Props) {
    const dialogRef = useRef<HTMLDialogElement>(null);
    const emailRef = useRef<HTMLInputElement>(null);

    useEffect(() => {
        const dialog = dialogRef.current;
        const viewport = window.visualViewport;

        const updateViewport = () => {
            dialog?.style.setProperty(
                '--reset-viewport-top',
                `${viewport?.offsetTop ?? 0}px`,
            );
        };

        updateViewport();
        viewport?.addEventListener('resize', updateViewport);
        viewport?.addEventListener('scroll', updateViewport);
        window.addEventListener('resize', updateViewport);

        if (dialog && !dialog.open) {
            dialog.showModal();
            emailRef.current?.focus({ preventScroll: true });
        }

        return () => {
            viewport?.removeEventListener('resize', updateViewport);
            viewport?.removeEventListener('scroll', updateViewport);
            window.removeEventListener('resize', updateViewport);
        };
    }, []);

    return (
        <dialog
            id="forgot-password-dialog"
            ref={dialogRef}
            onClose={onClose}
            aria-labelledby="forgot-password-title"
            aria-describedby="forgot-password-description"
            className="fixed inset-0 m-auto max-h-none w-[calc(100%_-_2rem)] max-w-md overflow-visible rounded-2xl border-0 bg-white p-0 text-soft-black shadow-2xl shadow-brand-blue/25 backdrop:bg-brand-blue/45 backdrop:backdrop-blur-sm max-md:top-[calc(var(--reset-viewport-top,0px)_+_0.75rem)] max-md:bottom-auto max-md:my-0"
        >
            <div className="p-4 md:p-8">
                <div className="relative">
                    <div className="space-y-2 md:space-y-3">
                        <h2
                            id="forgot-password-title"
                            className="pr-10 text-xl font-semibold tracking-tight text-soft-black md:text-2xl"
                        >
                            Reset password
                        </h2>
                        <p
                            id="forgot-password-description"
                            className="text-sm leading-relaxed text-ash-500"
                        >
                            Get a reset link by email.
                        </p>
                    </div>

                    <Button
                        type="button"
                        variant="ghost"
                        aria-label="Close password reset dialog"
                        className="absolute -top-2 -right-2 size-11 rounded-lg bg-transparent text-ash-500 shadow-none transition-colors hover:bg-ash-100 hover:text-brand-blue focus-visible:ring-2 focus-visible:ring-brand-blue/25"
                        onClick={() => dialogRef.current?.close()}
                    >
                        <X aria-hidden="true" className="size-5" />
                    </Button>
                </div>

                <Form
                    {...email.form()}
                    errorBag="forgotPassword"
                    onSuccess={() => dialogRef.current?.close()}
                    autoComplete="on"
                    className="mt-4 space-y-4 md:mt-6 md:space-y-5"
                >
                    {({ processing, errors }) => (
                        <>
                            <div className="grid gap-2">
                                <Label
                                    htmlFor="forgot-password-email"
                                    className="text-sm font-medium text-ash-700"
                                >
                                    Email address
                                </Label>
                                <Input
                                    id="forgot-password-email"
                                    ref={emailRef}
                                    name="email"
                                    type="email"
                                    required
                                    autoComplete="email"
                                    autoCapitalize="none"
                                    spellCheck={false}
                                    placeholder="Enter your email"
                                    aria-invalid={Boolean(errors.email)}
                                    aria-describedby={
                                        errors.email
                                            ? 'forgot-password-email-error'
                                            : undefined
                                    }
                                    className={fieldClass}
                                />
                                {errors.email && (
                                    <div
                                        id="forgot-password-email-error"
                                        role="alert"
                                        className="text-sm text-brand-red"
                                    >
                                        <InputError
                                            message={errors.email}
                                            className="text-brand-red dark:text-brand-red"
                                        />
                                    </div>
                                )}
                            </div>

                            <Button
                                type="submit"
                                className="h-12 w-full rounded-lg bg-brand-blue text-sm font-medium text-white shadow-none transition-colors hover:bg-brand-blue-hover focus-visible:border-brand-blue focus-visible:ring-2 focus-visible:ring-brand-blue/25 disabled:cursor-not-allowed disabled:opacity-70 dark:hover:bg-brand-blue-hover"
                                disabled={processing}
                                data-test="email-password-reset-link-button"
                            >
                                {processing && (
                                    <LoaderCircle
                                        aria-hidden="true"
                                        className="size-4 animate-spin"
                                    />
                                )}
                                {processing ? 'Sending…' : 'Send reset link'}
                                {!processing && (
                                    <ArrowRight
                                        aria-hidden="true"
                                        className="size-4"
                                    />
                                )}
                            </Button>
                        </>
                    )}
                </Form>
            </div>
        </dialog>
    );
}
