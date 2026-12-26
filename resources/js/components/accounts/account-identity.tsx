import type { ReactNode } from 'react';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import type { Account } from '@/types/accounts';

export default function AccountIdentity({
    account,
    roleLabel,
    roleDetails,
    heading = 'h2',
    appearance = 'compact',
    children,
}: {
    account: Pick<Account, 'name' | 'email' | 'profile_pic'>;
    roleLabel: string;
    roleDetails?: ReactNode;
    heading?: 'h1' | 'h2' | 'h3';
    appearance?: 'compact' | 'profile';
    children?: ReactNode;
}) {
    const Heading = heading;
    return (
        <header
            className={`flex min-w-0 text-left ${appearance === 'profile' ? 'flex-wrap items-center gap-4 sm:gap-5' : 'gap-3'}`}
        >
            <Avatar
                className={
                    appearance === 'profile'
                        ? 'size-24 shrink-0 sm:size-28'
                        : 'size-14 shrink-0'
                }
            >
                <AvatarImage
                    src={account.profile_pic ?? undefined}
                    alt={account.name}
                    className="object-cover"
                />
                <AvatarFallback className="bg-brand-blue-light font-semibold text-brand-blue">
                    {account.name.trim().slice(0, 1).toUpperCase()}
                </AvatarFallback>
            </Avatar>
            <div className="min-w-0 flex-1 basis-48">
                <Heading
                    className={`font-semibold break-words text-brand-blue ${appearance === 'profile' ? 'text-2xl tracking-tight sm:text-3xl' : 'text-base'}`}
                >
                    {account.name}
                </Heading>
                <p className="text-sm break-all text-ash-600">
                    {account.email}
                </p>
                <p className="mt-1 text-sm font-medium break-words text-brand-blue">
                    {roleLabel}
                    {roleDetails}
                </p>
                {children}
            </div>
        </header>
    );
}
