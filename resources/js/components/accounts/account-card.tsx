import type { ReactNode } from 'react';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import AccountVerificationIndicator from '@/components/accounts/account-verification';
import type { Account } from '@/types/accounts';
import type { VerificationCheck } from '@/lib/account-verification';

export default function AccountCard({
    account,
    roleLabel,
    designation,
    verified,
    checks,
    activation,
    actions,
    qualifications,
    extra,
}: {
    account: Account;
    roleLabel: string;
    designation?: string | null;
    verified: boolean;
    checks: VerificationCheck[];
    activation: ReactNode;
    actions: ReactNode;
    qualifications?: ReactNode;
    extra?: ReactNode;
}) {
    return (
        <article
            className={`flex h-full min-w-0 flex-col gap-3 rounded-xl border p-4 transition-colors ${account.account_status === 'active' ? 'border-ash-200 bg-white' : 'border-ash-200 bg-ash-50'}`}
        >
            <header className="min-w-0 space-y-2 text-center">
                <div className="relative mx-auto mb-3 size-20">
                    <Avatar className="size-20">
                        <AvatarImage
                            src={account.profile_pic ?? undefined}
                            alt={account.name}
                            className="object-cover"
                        />
                        <AvatarFallback className="bg-brand-blue-light text-xl font-semibold text-brand-blue">
                            {account.name
                                .trim()
                                .split(/\s+/)
                                .slice(0, 2)
                                .map((part) => part[0])
                                .join('')
                                .toUpperCase()}
                        </AvatarFallback>
                    </Avatar>
                    <AccountVerificationIndicator
                        name={account.name}
                        verified={verified}
                        checks={checks}
                    />
                </div>
                <h2 className="text-base font-semibold break-words text-brand-blue">
                    {account.name}
                </h2>
                <p className="text-sm break-all text-ash-600">
                    {account.email}
                </p>
                <div className="flex flex-wrap items-center justify-center gap-2 text-xs">
                    <span className="rounded-md bg-brand-blue-light px-2 py-1 font-medium text-brand-blue">
                        {roleLabel}
                    </span>
                    {designation && (
                        <span className="text-ash-600">{designation}</span>
                    )}
                </div>
            </header>
            <div className="mt-auto space-y-3 pt-2">
                {qualifications}
                {extra}
                {activation}
                <div className="grid grid-cols-[repeat(auto-fit,minmax(7rem,1fr))] gap-2">
                    {actions}
                </div>
            </div>
        </article>
    );
}
