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
    grouped = false,
}: {
    account: Account;
    grouped?: boolean;
}) {
    const fields = accountDetailFields(account).map((field) => ({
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
    }));
    if (!grouped) return <DetailGrid fields={fields} />;
    const work = [
        'Employee code',
        'Zone',
        'Assigned zone',
        'Driving licence',
        'Vehicle',
        'Onboarding',
        'Latitude',
        'Longitude',
    ];
    const groups = [
        {
            title: 'Work & Role Information',
            items: fields.filter((field) => work.includes(field.label)),
        },
        {
            title: 'Contact & Personal Information',
            items: fields.filter(
                (field) =>
                    !work.includes(field.label) &&
                    field.label !== 'Security level',
            ),
        },
        {
            title: 'Security',
            items: fields.filter((field) => field.label === 'Security level'),
        },
    ];
    return (
        <div className="space-y-4">
            {groups
                .filter((group) => group.items.length > 0)
                .map((group) => (
                    <section key={group.title} className="space-y-3">
                        <h3 className="text-sm font-semibold text-brand-blue">
                            {group.title}
                        </h3>
                        <DetailGrid fields={group.items} />
                    </section>
                ))}
        </div>
    );
}
