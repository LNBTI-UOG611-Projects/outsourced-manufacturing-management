import { Form, Head } from '@inertiajs/react';
import { useState } from 'react';
import PasswordStrength, {
    isStrongPassword,
} from '@/components/password-strength';
import { ArrowRight, KeyRound } from 'lucide-react';
import { LoginLayout } from '@/pages/auth/login';
import InputError from '@/components/input-error';
import PasswordInput from '@/components/password-input';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { update } from '@/routes/password';

type Props = {
    token: string;
    email: string;
    passwordRules: string;
};

const fieldClass =
    'h-12 rounded-lg border-ash-300 bg-white pl-4 pr-12 text-base text-soft-black shadow-none transition-colors placeholder:text-ash-500 hover:border-ash-400 focus-visible:border-brand-blue focus-visible:ring-2 focus-visible:ring-brand-blue/15 aria-invalid:border-brand-red aria-invalid:ring-brand-red/20 md:text-base dark:bg-white';

const readOnlyFieldClass =
    'h-12 cursor-default rounded-lg border-ash-200 bg-ash-100 px-4 text-base text-ash-600 shadow-none focus-visible:border-brand-blue focus-visible:ring-2 focus-visible:ring-brand-blue/15 md:text-base dark:bg-ash-100';

export default function ResetPassword({ token, email, passwordRules }: Props) {
    const [password, setPassword] = useState('');
    const [confirmation, setConfirmation] = useState('');
    return (
        <>
            <Head title="Reset password" />

            <header className="mb-7 text-left">
                <div className="mb-5 flex items-center gap-3">
                    <span
                        aria-hidden="true"
                        className="flex size-10 shrink-0 items-center justify-center rounded-lg bg-brand-blue text-white"
                    >
                        <KeyRound className="size-5" />
                    </span>
                    <span className="text-xs font-semibold tracking-[0.12em] text-brand-blue uppercase">
                        Account recovery
                    </span>
                </div>
                <h1
                    id="login-title"
                    className="text-[28px] leading-tight font-semibold tracking-tight text-soft-black md:text-[30px]"
                >
                    Set a new password
                </h1>
                <p className="mt-3 text-sm leading-relaxed text-ash-600">
                    Choose a strong password to secure your account.
                </p>
            </header>

            <Form
                {...update.form()}
                transform={(data) => ({ ...data, token, email })}
                resetOnSuccess={['password', 'password_confirmation']}
            >
                {({ processing, errors }) => (
                    <div className="grid gap-5">
                        <div className="grid gap-2">
                            <Label
                                htmlFor="email"
                                className="text-sm font-medium text-ash-700"
                            >
                                Email address
                            </Label>
                            <Input
                                id="email"
                                aria-invalid={Boolean(errors.email)}
                                aria-describedby={
                                    errors.email
                                        ? 'reset-email-error'
                                        : undefined
                                }
                                type="email"
                                name="email"
                                autoComplete="email"
                                value={email}
                                className={readOnlyFieldClass}
                                readOnly
                            />
                            <InputError
                                id="reset-email-error"
                                role="alert"
                                message={errors.email}
                                className="text-sm text-brand-red dark:text-brand-red"
                            />
                        </div>

                        <div className="grid gap-2">
                            <Label
                                htmlFor="password"
                                className="text-sm font-medium text-ash-700"
                            >
                                New password
                            </Label>
                            <PasswordInput
                                id="password"
                                aria-invalid={Boolean(errors.password)}
                                aria-describedby={
                                    errors.password
                                        ? 'reset-password-error'
                                        : undefined
                                }
                                name="password"
                                value={password}
                                onChange={(event) =>
                                    setPassword(event.target.value)
                                }
                                autoComplete="new-password"
                                className={fieldClass}
                                autoFocus
                                placeholder="Enter new password"
                                passwordrules={passwordRules}
                            />
                            <PasswordStrength value={password} />
                            <InputError
                                id="reset-password-error"
                                role="alert"
                                message={errors.password}
                                className="text-sm text-brand-red dark:text-brand-red"
                            />
                        </div>

                        <div className="grid gap-2">
                            <Label
                                htmlFor="password_confirmation"
                                className="text-sm font-medium text-ash-700"
                            >
                                Confirm password
                            </Label>
                            <PasswordInput
                                id="password_confirmation"
                                aria-invalid={Boolean(
                                    errors.password_confirmation,
                                )}
                                aria-describedby={
                                    errors.password_confirmation
                                        ? 'reset-password_confirmation-error'
                                        : undefined
                                }
                                name="password_confirmation"
                                value={confirmation}
                                onChange={(event) =>
                                    setConfirmation(event.target.value)
                                }
                                autoComplete="new-password"
                                className={fieldClass}
                                placeholder="Re-enter new password"
                                passwordrules={passwordRules}
                            />
                            <InputError
                                id="reset-password_confirmation-error"
                                role="alert"
                                message={errors.password_confirmation}
                                className="text-sm text-brand-red dark:text-brand-red"
                            />
                        </div>

                        <Button
                            type="submit"
                            className="mt-1 h-12 w-full gap-2 rounded-lg bg-brand-blue text-sm font-semibold text-white shadow-none transition-colors hover:bg-brand-blue-hover focus-visible:border-brand-blue focus-visible:ring-2 focus-visible:ring-brand-blue/25 disabled:cursor-not-allowed disabled:opacity-70 dark:hover:bg-brand-blue-hover"
                            disabled={
                                processing ||
                                !isStrongPassword(password) ||
                                password !== confirmation
                            }
                            data-test="reset-password-button"
                        >
                            {processing && <Spinner />}
                            {processing
                                ? 'Resetting password?'
                                : 'Reset password'}
                            {!processing && (
                                <ArrowRight
                                    aria-hidden="true"
                                    className="size-4"
                                />
                            )}
                        </Button>
                    </div>
                )}
            </Form>
        </>
    );
}

ResetPassword.layout = [LoginLayout];
