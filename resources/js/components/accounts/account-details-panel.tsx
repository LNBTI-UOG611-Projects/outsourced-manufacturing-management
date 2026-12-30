import { type ReactNode } from 'react';
import AccountPanel from '@/components/accounts/account-panel';
import AccountIdentity from '@/components/accounts/account-identity';
import AccountPersonalDetails from '@/components/accounts/account-personal-details';
import WorkerProfileTabs from '@/components/accounts/worker-profile-tabs';
import type { WorkerProfileTab } from '@/lib/worker-profile';
import type { Account } from '@/types/accounts';
import type { VerificationCheck } from '@/lib/account-verification';
import { VerificationSummary } from '@/components/accounts/account-verification';

export type AccountDetailsPanelProps = {
    account: Account;
    roleLabel: string;
    verified: boolean;
    checks?: VerificationCheck[];
    open: boolean;
    onOpenChange: (open: boolean) => void;
    tab: WorkerProfileTab;
    onTabChange: (tab: WorkerProfileTab) => void;
    qualifications?: ReactNode;
    actions?: ReactNode;
};

export default function AccountDetailsPanel({
    account,
    roleLabel,
    verified,
    checks = [],
    open,
    onOpenChange,
    tab,
    onTabChange,
    qualifications,
    actions,
}: AccountDetailsPanelProps) {
    const worker = account.role === 'outside_worker';
    return (
        <AccountPanel
            open={open}
            onOpenChange={onOpenChange}
            title={worker ? 'Worker Details' : 'Account details'}
            description="Profile information, verification and existing account actions."
            header={
                <>
                    <AccountIdentity
                        account={account}
                        roleLabel={roleLabel}
                        heading="h3"
                    />
                    {worker && (
                        <WorkerProfileTabs
                            accountId={account.user_id}
                            value={tab}
                            onChange={onTabChange}
                        />
                    )}
                </>
            }
        >
            <div
                hidden={worker && tab !== 'personal'}
                {...(worker
                    ? {
                          role: 'tabpanel',
                          id: `worker-${account.user_id}-panel-personal`,
                          'aria-labelledby': `worker-${account.user_id}-tab-personal`,
                          tabIndex: 0,
                      }
                    : {})}
            >
                <section
                    aria-label="Verification"
                    className="mb-4 space-y-2 border-b border-ash-200 pb-3"
                >
                    <h3 className="text-sm font-semibold text-brand-blue">
                        Verification
                    </h3>
                    <VerificationSummary verified={verified} checks={checks} />
                </section>
                <AccountPersonalDetails account={account} grouped />
            </div>
            {worker && open && (
                <div
                    role="tabpanel"
                    id={`worker-${account.user_id}-panel-qualifications`}
                    aria-labelledby={`worker-${account.user_id}-tab-qualifications`}
                    tabIndex={0}
                    hidden={tab !== 'qualifications'}
                >
                    {qualifications ?? (
                        <p className="text-sm text-ash-500">
                            Qualifications are managed through the assigned
                            Supervisor's Zone Staff view.
                        </p>
                    )}
                </div>
            )}
            {actions}
        </AccountPanel>
    );
}
