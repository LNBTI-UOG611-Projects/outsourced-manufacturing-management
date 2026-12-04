import { useRef, useState } from 'react';
import PasswordInput from '@/components/password-input';
import {
    Dialog,
    DialogContent,
    DialogTitle,
    DialogDescription,
} from '@/components/ui/dialog';
import { store as confirmPassword } from '@/routes/password/confirm';
import Heading from '@/components/heading';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';

export type TwoFactorStatus = 'disabled' | 'pending' | 'enabled';

type Props = {
    initialStatus: TwoFactorStatus;
};

class PasswordConfirmationRequired extends Error {}

const setupUrl = '/user/two-factor-authentication';

async function fortifyRequest(
    path: string,
    method: 'GET' | 'POST' | 'DELETE' = 'GET',
    body?: { code: string } | { password: string },
): Promise<Response> {
    const headers = new Headers({ Accept: 'application/json' });

    if (method !== 'GET') {
        const prefix = 'XSRF-TOKEN=';
        const cookie = document.cookie
            .split(';')
            .map((part) => part.trim())
            .find((part) => part.startsWith(prefix));

        if (cookie) {
            headers.set(
                'X-XSRF-TOKEN',
                decodeURIComponent(cookie.slice(prefix.length)),
            );
        }
    }

    const options: RequestInit = {
        method,
        headers,
        credentials: 'same-origin',
    };

    if (method !== 'GET' && body !== undefined) {
        headers.set('Content-Type', 'application/json');
        options.body = JSON.stringify(body);
    }

    const response = await fetch(path, options);

    if (response.status === 423) {
        throw new PasswordConfirmationRequired();
    }

    if (
        response.status === 401 ||
        response.status === 419 ||
        response.redirected
    ) {
        throw new Error('Refresh this page or sign in again, then retry.');
    }

    if (response.status === 422) {
        const result: { errors?: { code?: string[]; password?: string[] } } =
            await response.json();

        throw new Error(
            result.errors?.password?.[0] ??
                result.errors?.code?.[0] ??
                'Check the authenticator code and try again.',
        );
    }

    if (!response.ok) {
        throw new Error(
            `The request failed (${response.status}). Please try again.`,
        );
    }

    return response;
}

export default function TwoFactorSettings({ initialStatus }: Props) {
    const [status, setStatus] = useState(initialStatus);
    const [qrSvg, setQrSvg] = useState<string | null>(null);
    const [code, setCode] = useState('');
    const [recoveryCodes, setRecoveryCodes] = useState<string[]>([]);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [confirmationOpen, setConfirmationOpen] = useState(false);
    const [password, setPassword] = useState('');
    const [confirmationError, setConfirmationError] = useState('');
    const [confirming, setConfirming] = useState(false);
    const pendingAction = useRef<(() => Promise<void>) | null>(null);

    function closeConfirmation(open: boolean) {
        setConfirmationOpen(open);
        if (!open) {
            setPassword('');
            setConfirmationError('');
            pendingAction.current = null;
        }
    }

    async function submitConfirmation() {
        setConfirming(true);
        setConfirmationError('');
        try {
            await fortifyRequest(confirmPassword.url(), 'POST', { password });
            const action = pendingAction.current;
            closeConfirmation(false);
            if (action) {
                await run(action);
            }
        } catch (problem) {
            setConfirmationError(
                problem instanceof Error
                    ? problem.message
                    : 'Unable to confirm your password. Try again.',
            );
        } finally {
            setPassword('');
            setConfirming(false);
        }
    }

    async function run(action: () => Promise<void>) {
        setBusy(true);
        setError('');

        try {
            await action();
        } catch (problem) {
            if (problem instanceof PasswordConfirmationRequired) {
                pendingAction.current = action;
                setConfirmationError('');
                setConfirmationOpen(true);
                return;
            }
            setError(
                problem instanceof Error
                    ? problem.message
                    : 'Something went wrong. Please try again.',
            );
        } finally {
            setBusy(false);
        }
    }

    async function loadQrCode() {
        const response = await fortifyRequest('/user/two-factor-qr-code');
        const result: { svg?: string } = await response.json();

        if (!result.svg) {
            throw new Error(
                'Could not load the QR code. Refresh and try again.',
            );
        }

        setQrSvg(result.svg);
    }

    async function enable() {
        await fortifyRequest(setupUrl, 'POST');
        setStatus('pending');
        await loadQrCode();
    }

    async function confirm() {
        await fortifyRequest(
            '/user/confirmed-two-factor-authentication',
            'POST',
            { code },
        );

        setStatus('enabled');
        setCode('');
        setQrSvg(null);
    }

    async function showRecoveryCodes() {
        const response = await fortifyRequest(
            '/user/two-factor-recovery-codes',
        );
        const codes: string[] = await response.json();

        setRecoveryCodes(codes);
    }

    async function disable() {
        await fortifyRequest(setupUrl, 'DELETE');

        setStatus('disabled');
        setQrSvg(null);
        setCode('');
        setRecoveryCodes([]);
    }

    return (
        <section className="space-y-4 border-t pt-6" aria-busy={busy}>
            <Heading
                variant="small"
                title="Two-factor authentication"
                description="Protect your account with a code from an authenticator app."
            />

            <p className="text-sm" role="status">
                {status === 'enabled'
                    ? 'Enabled'
                    : status === 'pending'
                      ? 'Setup incomplete'
                      : 'Disabled'}
            </p>

            {error && (
                <p role="alert" className="text-sm text-brand-red">
                    {error}
                </p>
            )}

            <Dialog open={confirmationOpen} onOpenChange={closeConfirmation}>
                <DialogContent className="application-shell max-h-[90dvh] overflow-y-auto rounded-2xl border-0 bg-ash-50 p-6 text-soft-black sm:max-w-md [&>button]:flex [&>button]:size-11 [&>button]:items-center [&>button]:justify-center [&>button]:text-ash-500">
                    <DialogTitle className="pr-10 text-xl font-semibold">
                        Confirm your password
                    </DialogTitle>
                    <DialogDescription className="text-sm text-ash-500">
                        Enter your current password to continue with 2FA.
                    </DialogDescription>
                    <form
                        className="space-y-4"
                        onSubmit={(event) => {
                            event.preventDefault();
                            void submitConfirmation();
                        }}
                    >
                        <div className="grid gap-2">
                            <Label htmlFor="two-factor-password">
                                Current password
                            </Label>
                            <PasswordInput
                                id="two-factor-password"
                                autoComplete="current-password"
                                required
                                value={password}
                                onChange={(event) =>
                                    setPassword(event.target.value)
                                }
                                aria-invalid={Boolean(confirmationError)}
                                aria-describedby={
                                    confirmationError
                                        ? 'two-factor-password-error'
                                        : undefined
                                }
                                className="h-12 border-ash-300 bg-white text-base text-soft-black aria-invalid:border-brand-red aria-invalid:ring-brand-red/20 md:text-base dark:bg-white"
                            />
                            {confirmationError && (
                                <p
                                    id="two-factor-password-error"
                                    role="alert"
                                    className="text-sm text-brand-red"
                                >
                                    {confirmationError}
                                </p>
                            )}
                        </div>
                        <Button
                            type="submit"
                            disabled={confirming}
                            className="h-12 w-full bg-brand-blue text-white hover:bg-brand-blue-hover dark:hover:bg-brand-blue-hover"
                        >
                            {confirming ? 'Confirming?' : 'Confirm password'}
                        </Button>
                    </form>
                </DialogContent>
            </Dialog>

            {status === 'disabled' && (
                <div>
                    <Button
                        type="button"
                        disabled={busy || confirmationOpen}
                        onClick={() => void run(enable)}
                    >
                        Enable 2FA
                    </Button>
                </div>
            )}

            {status === 'pending' && (
                <div className="space-y-4">
                    {qrSvg ? (
                        <img
                            alt="Scan this QR code with your authenticator app"
                            src={`data:image/svg+xml;charset=utf-8,${encodeURIComponent(qrSvg)}`}
                            className="h-40 w-40 rounded-md bg-white p-2"
                        />
                    ) : (
                        <Button
                            type="button"
                            disabled={busy || confirmationOpen}
                            onClick={() => void run(loadQrCode)}
                        >
                            Show setup QR code
                        </Button>
                    )}

                    <form
                        className="space-y-3"
                        onSubmit={(event) => {
                            event.preventDefault();
                            void run(confirm);
                        }}
                    >
                        <Label htmlFor="two-factor-setup-code">
                            Authenticator code
                        </Label>

                        <input
                            id="two-factor-setup-code"
                            type="text"
                            inputMode="numeric"
                            autoComplete="one-time-code"
                            maxLength={6}
                            pattern="[0-9]{6}"
                            required
                            value={code}
                            onChange={(event) => setCode(event.target.value)}
                            className="block w-full max-w-xs rounded-md border bg-background p-2"
                        />

                        <Button
                            type="submit"
                            disabled={busy || confirmationOpen}
                        >
                            Verify and enable 2FA
                        </Button>
                    </form>
                </div>
            )}

            {status === 'enabled' && (
                <div className="space-y-3">
                    <Button
                        type="button"
                        variant="outline"
                        disabled={busy || confirmationOpen}
                        onClick={() => {
                            if (recoveryCodes.length > 0) {
                                setRecoveryCodes([]);
                            } else {
                                void run(showRecoveryCodes);
                            }
                        }}
                    >
                        {recoveryCodes.length > 0
                            ? 'Hide recovery codes'
                            : 'Show recovery codes'}
                    </Button>

                    {recoveryCodes.length > 0 && (
                        <div className="space-y-2">
                            <p className="text-sm">
                                Save these codes somewhere private.
                            </p>

                            <ul className="space-y-1 font-mono text-sm">
                                {recoveryCodes.map((recoveryCode) => (
                                    <li key={recoveryCode}>{recoveryCode}</li>
                                ))}
                            </ul>
                        </div>
                    )}
                </div>
            )}

            {status !== 'disabled' && (
                <div>
                    <Button
                        type="button"
                        variant="outline"
                        disabled={busy || confirmationOpen}
                        onClick={() => void run(disable)}
                    >
                        {status === 'pending' ? 'Cancel setup' : 'Disable 2FA'}
                    </Button>
                </div>
            )}
        </section>
    );
}
