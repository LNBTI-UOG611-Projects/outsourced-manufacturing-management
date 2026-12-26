import { ShieldCheck, TriangleAlert } from 'lucide-react';
import DetailGrid from '@/components/accounts/detail-grid';
import {
    accountDetailFields,
    formatAccountDetail,
} from '@/lib/account-details';
import type { Account } from '@/types/accounts';

const tones = {
    positive: 'bg-green-50 text-green-700',
    negative: 'bg-brand-red-light text-brand-red',
    warning: 'bg-orange-50 text-orange-700',
};

export default function AccountPersonalDetails({
    account,
}: {
    account: Account;
}) {
    return (
        <DetailGrid
            fields={accountDetailFields(account).map((field) => ({
                label: field.label,
                value: (
                    <>
                        {field.label !== 'Security level' &&
                            formatAccountDetail(field.value)}
                        {field.badge && (
                            <span
                                className={`inline-flex items-center gap-1.5 rounded-md px-2.5 py-1 text-xs font-medium ${field.label === 'Security level' ? '' : 'ml-2'} ${tones[field.badge.tone]}`}
                            >
                                {field.label === 'Security level' &&
                                    (account.two_factor_enabled ? (
                                        <ShieldCheck
                                            aria-hidden="true"
                                            className="size-4"
                                        />
                                    ) : (
                                        <TriangleAlert
                                            aria-hidden="true"
                                            className="size-4"
                                        />
                                    ))}
                                {field.badge.label}
                            </span>
                        )}
                    </>
                ),
            }))}
        />
    );
}
