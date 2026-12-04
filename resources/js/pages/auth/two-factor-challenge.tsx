import { Head, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { LoginLayout } from '@/pages/auth/login';
import { store } from '@/routes/two-factor/login';
import { ArrowRight, KeyRound, ShieldCheck } from 'lucide-react';

export default function TwoFactorChallenge() {
    const [usingRecoveryCode, setUsingRecoveryCode] = useState(false);

    const { data, setData, post, processing, errors, reset, clearErrors } =
        useForm({
            code: '',
            recovery_code: '',
        });

    const field = usingRecoveryCode ? 'recovery_code' : 'code';
    const label = usingRecoveryCode ? 'Recovery code' : 'Authenticator code';
    const error = errors[field] ?? errors.code ?? errors.recovery_code;

    return (
        <>
            <Head title="Two-factor authentication" />

            <header className="mb-7 text-left">
                <div className="mb-5 flex items-center gap-3">
                    <span
                        aria-hidden="true"
                        className="flex size-10 shrink-0 items-center justify-center rounded-lg bg-brand-blue text-white"
                    >
                        <ShieldCheck className="size-5" />
                    </span>
                    <span className="text-xs font-semibold tracking-[0.12em] text-brand-blue uppercase">
                        Sign-in security
                    </span>
                </div>
                <h1
                    id="login-title"
                    className="text-[28px] leading-tight font-semibold tracking-tight text-soft-black md:text-[30px]"
                >
                    Verify your sign-in
                </h1>
                <p className="mt-3 text-sm leading-relaxed text-ash-600">
                    {usingRecoveryCode
                        ? 'Enter one of your unused recovery codes.'
                        : 'Enter the 6-digit code from your authenticator app.'}
                </p>
            </header>

            <form
                className="space-y-5"
                onSubmit={(event) => {
                    event.preventDefault();

                    post(store.url(), {
                        onFinish: () => reset(),
                    });
                }}
            >
                <div className="grid gap-2">
                    <label
                        htmlFor="two-factor-code"
                        className="block text-sm font-medium text-ash-700"
                    >
                        {label}
                    </label>

                    <input
                        id="two-factor-code"
                        name={field}
                        type="text"
                        inputMode={usingRecoveryCode ? 'text' : 'numeric'}
                        autoComplete={
                            usingRecoveryCode ? 'off' : 'one-time-code'
                        }
                        autoCapitalize="none"
                        spellCheck={false}
                        placeholder={
                            usingRecoveryCode ? 'Enter recovery code' : '000000'
                        }
                        maxLength={usingRecoveryCode ? undefined : 6}
                        pattern={usingRecoveryCode ? undefined : '[0-9]{6}'}
                        value={data[field]}
                        onChange={(event) => setData(field, event.target.value)}
                        aria-invalid={Boolean(error)}
                        aria-describedby={
                            error ? 'two-factor-code-error' : undefined
                        }
                        className={`h-14 w-full rounded-lg border border-ash-300 bg-ash-50 px-4 text-base text-soft-black transition-colors outline-none placeholder:text-ash-500 hover:border-ash-400 focus-visible:border-brand-blue focus-visible:bg-white focus-visible:ring-2 focus-visible:ring-brand-blue/15 aria-invalid:border-brand-red aria-invalid:ring-2 aria-invalid:ring-brand-red/20 ${
                            usingRecoveryCode
                                ? ''
                                : 'text-center font-mono text-2xl font-medium tracking-[0.3em]'
                        }`}
                        required
                    />

                    {error && (
                        <p
                            id="two-factor-code-error"
                            role="alert"
                            className="text-sm text-brand-red"
                        >
                            {error}
                        </p>
                    )}
                </div>

                <button
                    type="submit"
                    disabled={processing}
                    className="flex h-12 w-full items-center justify-center gap-2 rounded-lg bg-brand-blue px-4 text-sm font-semibold text-white transition-colors hover:bg-brand-blue-hover focus-visible:ring-2 focus-visible:ring-brand-blue/25 focus-visible:outline-none disabled:cursor-not-allowed disabled:opacity-70"
                >
                    {processing ? 'Verifying…' : 'Verify and sign in'}
                    {!processing && (
                        <ArrowRight aria-hidden="true" className="size-4" />
                    )}
                </button>

                <div className="border-t border-ash-200 pt-4 text-center">
                    <p className="text-xs leading-relaxed text-ash-500">
                        {usingRecoveryCode
                            ? 'Have access to your authenticator app?'
                            : 'Can’t access your authenticator app?'}
                    </p>
                    <button
                        type="button"
                        disabled={processing}
                        className="inline-flex min-h-11 items-center gap-2 rounded px-2 text-sm font-medium text-brand-blue no-underline transition-colors hover:text-brand-blue-hover focus-visible:ring-2 focus-visible:ring-brand-blue/25 focus-visible:outline-none disabled:cursor-not-allowed disabled:opacity-50"
                        onClick={() => {
                            reset();
                            clearErrors();
                            setUsingRecoveryCode((current) => !current);
                        }}
                    >
                        <KeyRound aria-hidden="true" className="size-4" />
                        {usingRecoveryCode
                            ? 'Use an authenticator code'
                            : 'Use a recovery code'}
                    </button>
                </div>
            </form>
        </>
    );
}

TwoFactorChallenge.layout = [LoginLayout];
