import { Head } from '@inertiajs/react';
import AccountSecurity from '@/components/account-security';
import type { TwoFactorStatus } from '@/components/two-factor-settings';

export default function Security(props: {
    passwordRules: string;
    twoFactorStatus: TwoFactorStatus | null;
}) {
    return (
        <>
            <Head title="Security settings" />
            <AccountSecurity {...props} />
        </>
    );
}
