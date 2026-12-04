import { Form, Head } from '@inertiajs/react';
import { ArrowRight } from 'lucide-react';
import { useState, type PropsWithChildren } from 'react';
import whiteLogo from '@/assets/brand/white_logo.svg';
import loginBackground from '@/assets/images/Login.png';
import ForgotPasswordDialog from '@/components/forgot-password-dialog';
import PasswordInput from '@/components/password-input';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { store } from '@/routes/login';

type Props = {
    status?: string;
    canResetPassword: boolean;
};

const fieldClass =
    'h-12 rounded-lg border-ash-300 bg-white px-4 text-base text-soft-black shadow-none transition-colors placeholder:text-ash-500 hover:border-ash-400 focus-visible:border-brand-blue focus-visible:ring-2 focus-visible:ring-brand-blue/15 aria-invalid:border-brand-red aria-invalid:ring-brand-red/15 md:text-base dark:bg-white';

export function LoginLayout({ children }: PropsWithChildren) {
    return (
        <main
            aria-labelledby="login-title"
            className="iomdms-login grid min-h-dvh place-items-stretch bg-white text-soft-black selection:bg-brand-red selection:text-white md:place-items-center md:bg-ash-100 md:px-8 md:py-10"
        >
            <div className="flex min-h-dvh w-full max-w-[960px] min-w-0 flex-col overflow-hidden bg-white md:grid md:min-h-[600px] md:grid-cols-2 md:rounded-2xl md:shadow-xl md:shadow-brand-blue/15">
                <div className="relative isolate z-10 flex h-[clamp(7rem,calc(100dvh_-_28rem),20rem)] shrink-0 items-start justify-center overflow-hidden bg-brand-blue px-8 py-6 md:h-auto md:min-h-[600px] md:rounded-2xl md:py-20 md:shadow-[16px_0_32px_-12px_rgb(16_35_64/0.45)]">
                    <img
                        src={loginBackground}
                        alt=""
                        className="absolute inset-0 -z-20 size-full object-cover object-[center_58%] md:object-center"
                    />
                    <div
                        aria-hidden="true"
                        className="absolute inset-0 -z-10 bg-linear-to-b from-brand-blue/40 via-brand-blue/10 to-transparent md:from-brand-blue/20 md:via-transparent"
                    />
                    <img
                        src={whiteLogo}
                        alt="IOMDMS"
                        width={1588}
                        height={301}
                        className="h-auto w-52 max-w-full object-contain md:w-64"
                    />
                </div>
                <section className="relative z-20 -mt-6 flex min-w-0 flex-1 items-start justify-center rounded-t-[2rem] bg-white px-6 py-6 pb-[max(1.5rem,env(safe-area-inset-bottom))] shadow-[0_-12px_32px_-12px_rgb(16_35_64/0.4)] md:z-0 md:mt-0 md:rounded-none md:px-10 md:py-20 md:shadow-none lg:px-14">
                    <div className="w-full max-w-[360px]">{children}</div>
                </section>
            </div>
        </main>
    );
}

export default function Login({ status, canResetPassword }: Props) {
    const [showForgotPassword, setShowForgotPassword] = useState(false);

    return (
        <>
            <Head title="Sign in" />

            <header className="mb-5 space-y-2 text-left md:mb-8">
                <h1
                    id="login-title"
                    className="text-[28px] font-semibold tracking-tight text-soft-black md:text-[32px]"
                >
                    Sign in
                </h1>
                <p className="text-sm leading-relaxed text-ash-500">
                    Enter your email address and password to continue.
                </p>
            </header>

            {status && (
                <p
                    role="status"
                    className="mb-5 rounded-lg bg-brand-blue-light px-4 py-3 text-sm text-brand-blue"
                >
                    {status}
                </p>
            )}

            <Form
                {...store.form()}
                resetOnSuccess={['password']}
                autoComplete="on"
                className="space-y-4 md:space-y-5"
            >
                {({ processing, errors }) => {
                    const invalidCredentials =
                        errors.email ===
                        'These credentials do not match our records.';
                    const emailError = invalidCredentials
                        ? undefined
                        : errors.email;

                    return (
                        <>
                            {invalidCredentials && (
                                <p
                                    role="alert"
                                    className="rounded-lg bg-brand-red-light px-4 py-3 text-sm text-brand-red"
                                >
                                    We couldn’t sign you in. Check your email
                                    and password, then try again.
                                </p>
                            )}

                            <div className="grid gap-2">
                                <Label
                                    htmlFor="email"
                                    className="text-sm font-medium text-ash-700"
                                >
                                    Email address
                                </Label>
                                <Input
                                    id="email"
                                    name="email"
                                    type="email"
                                    required
                                    autoComplete="username"
                                    autoCapitalize="none"
                                    spellCheck={false}
                                    placeholder="Enter your email"
                                    aria-invalid={Boolean(emailError)}
                                    aria-describedby={
                                        emailError ? 'email-error' : undefined
                                    }
                                    className={fieldClass}
                                />
                                {emailError && (
                                    <p
                                        id="email-error"
                                        role="alert"
                                        className="text-sm text-brand-red"
                                    >
                                        {emailError}
                                    </p>
                                )}
                            </div>

                            <div className="grid gap-2">
                                <Label
                                    htmlFor="password"
                                    className="text-sm font-medium text-ash-700"
                                >
                                    Password
                                </Label>
                                <PasswordInput
                                    id="password"
                                    name="password"
                                    required
                                    autoComplete="current-password"
                                    placeholder="Enter your password"
                                    aria-invalid={Boolean(errors.password)}
                                    aria-describedby={
                                        errors.password
                                            ? 'password-error'
                                            : undefined
                                    }
                                    className={fieldClass}
                                />
                                {errors.password && (
                                    <p
                                        id="password-error"
                                        role="alert"
                                        className="text-sm text-brand-red"
                                    >
                                        {errors.password}
                                    </p>
                                )}
                            </div>

                            <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-1">
                                <div className="flex min-h-11 items-center gap-2.5">
                                    <Checkbox
                                        id="remember"
                                        name="remember"
                                        className="size-4 rounded-sm border-ash-300 focus-visible:ring-2 focus-visible:ring-brand-blue/25 data-[state=checked]:border-brand-blue data-[state=checked]:bg-brand-blue data-[state=checked]:text-white dark:bg-white dark:data-[state=checked]:bg-brand-blue"
                                    />
                                    <Label
                                        htmlFor="remember"
                                        className="inline-flex min-h-11 cursor-pointer items-center text-sm font-normal text-ash-600"
                                    >
                                        Remember me
                                    </Label>
                                </div>

                                {canResetPassword && (
                                    <button
                                        type="button"
                                        aria-haspopup="dialog"
                                        aria-controls={
                                            showForgotPassword
                                                ? 'forgot-password-dialog'
                                                : undefined
                                        }
                                        onClick={() =>
                                            setShowForgotPassword(true)
                                        }
                                        className="inline-flex min-h-11 items-center rounded text-sm font-medium text-brand-blue no-underline hover:text-brand-red hover:no-underline focus-visible:ring-2 focus-visible:ring-brand-blue/25 focus-visible:outline-none"
                                    >
                                        Forgot password?
                                    </button>
                                )}
                            </div>

                            <Button
                                type="submit"
                                disabled={processing}
                                data-test="login-button"
                                className="h-12 w-full rounded-lg bg-brand-blue text-sm font-medium text-white shadow-none transition-colors hover:bg-brand-blue-hover focus-visible:border-brand-blue focus-visible:ring-2 focus-visible:ring-brand-blue/25 disabled:cursor-not-allowed disabled:opacity-70 dark:hover:bg-brand-blue-hover"
                            >
                                {processing && <Spinner />}
                                {processing ? 'Signing in…' : 'Sign in'}
                                {!processing && (
                                    <ArrowRight
                                        aria-hidden="true"
                                        className="size-4"
                                    />
                                )}
                            </Button>
                        </>
                    );
                }}
            </Form>

            {canResetPassword && showForgotPassword && (
                <ForgotPasswordDialog
                    onClose={() => setShowForgotPassword(false)}
                />
            )}
        </>
    );
}

Login.layout = [LoginLayout];
