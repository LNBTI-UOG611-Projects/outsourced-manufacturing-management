import { Form, Head, router } from '@inertiajs/react';
import { X } from 'lucide-react';
import { useEffect, useRef } from 'react';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import Login, { LoginLayout } from '@/pages/auth/login';
import { logout } from '@/routes';
import { send } from '@/routes/verification';

export default function VerifyEmail({ status }: { status?: string }) {
    const dialogRef = useRef<HTMLDialogElement>(null);
    const returnToLogin = () => router.post(logout.url());

    useEffect(() => {
        const dialog = dialogRef.current;
        if (dialog && !dialog.open) {
            dialog.showModal();
        }
    }, []);

    return (
        <>
            <Login canResetPassword={false} />
            <Head title="Verify your email" />
            <dialog
                ref={dialogRef}
                aria-labelledby="verification-title"
                aria-describedby="verification-description"
                onCancel={(event) => {
                    event.preventDefault();
                    returnToLogin();
                }}
                className="fixed inset-0 m-auto w-[calc(100%_-_2rem)] max-w-md rounded-2xl border-0 bg-white p-6 text-soft-black shadow-2xl shadow-brand-blue/25 backdrop:bg-brand-blue/45 backdrop:backdrop-blur-sm md:p-8"
            >
                <header className="relative mb-6 space-y-2">
                    <h2
                        id="verification-title"
                        className="pr-10 text-xl font-semibold tracking-tight md:text-2xl"
                    >
                        Verify your email
                    </h2>
                    <p
                        id="verification-description"
                        className="text-sm leading-relaxed text-ash-500"
                    >
                        Verify your email to finish signing in.
                    </p>
                    <Button
                        type="button"
                        variant="ghost"
                        aria-label="Log out and return to sign in"
                        onClick={returnToLogin}
                        className="absolute -top-2 -right-2 size-11 rounded-lg text-ash-500 hover:bg-ash-100 hover:text-brand-blue focus-visible:ring-2 focus-visible:ring-brand-blue/25"
                    >
                        <X aria-hidden="true" className="size-5" />
                    </Button>
                </header>
                {status === 'verification-link-sent' && (
                    <p
                        role="status"
                        className="mb-4 rounded-lg bg-brand-blue-light px-4 py-3 text-sm text-brand-blue"
                    >
                        Verification link sent. Check your inbox and spam
                        folder.
                    </p>
                )}
                <Form {...send.form()} className="space-y-4">
                    {({ processing, errors }) => (
                        <>
                            {Object.keys(errors).length > 0 && (
                                <p
                                    role="alert"
                                    className="text-sm text-brand-red"
                                >
                                    {Object.values(errors).join(' ')}
                                </p>
                            )}
                            <Button
                                type="submit"
                                disabled={processing}
                                className="h-12 w-full rounded-lg bg-brand-blue text-sm font-medium text-white shadow-none hover:bg-brand-blue-hover focus-visible:ring-2 focus-visible:ring-brand-blue/25 dark:hover:bg-brand-blue-hover"
                            >
                                {processing && <Spinner />}
                                {processing
                                    ? 'Sending?'
                                    : 'Send verification link'}
                            </Button>
                        </>
                    )}
                </Form>
                <p className="mt-4 text-xs leading-relaxed text-ash-500">
                    Open the link in your email to continue. Closing this window
                    signs you out.
                </p>
            </dialog>
        </>
    );
}

VerifyEmail.layout = [LoginLayout];
