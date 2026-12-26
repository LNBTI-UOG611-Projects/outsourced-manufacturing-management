import { useRef, type ReactNode } from 'react';
import AccountIdentity from '@/components/accounts/account-identity';
import AccountPersonalDetails from '@/components/accounts/account-personal-details';
import AccountStatusBadges from '@/components/accounts/account-status-badges';
import WorkerProfileTabs from '@/components/accounts/worker-profile-tabs';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import type { WorkerProfileTab } from '@/lib/worker-profile';
import type { Account } from '@/types/accounts';

export type AccountDetailsDialogProps = {
    account: Account;
    roleLabel: string;
    verified: boolean;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    tab: WorkerProfileTab;
    onTabChange: (tab: WorkerProfileTab) => void;
    qualifications?: ReactNode;
    actions?: ReactNode;
};

export default function AccountDetailsDialog({
    account,
    roleLabel,
    verified,
    open,
    onOpenChange,
    tab,
    onTabChange,
    qualifications,
    actions,
}: AccountDetailsDialogProps) {
    const worker = account.role === 'outside_worker';
    const opener = useRef<HTMLElement | null>(null);
    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent
                className="application-shell max-h-[90dvh] grid-rows-[auto_minmax(0,1fr)] overflow-hidden rounded-2xl border-ash-200 bg-white p-6 text-soft-black shadow-xl sm:max-w-[960px] [&>button]:text-ash-500"
                onOpenAutoFocus={() => {
                    opener.current =
                        document.activeElement instanceof HTMLElement
                            ? document.activeElement
                            : null;
                }}
                onCloseAutoFocus={(event) => {
                    if (opener.current?.isConnected) {
                        event.preventDefault();
                        opener.current.focus({ preventScroll: true });
                    }
                }}
            >
                <DialogHeader className="space-y-3 text-left">
                    <DialogTitle className="pr-8 text-xl font-semibold text-brand-blue">
                        {worker ? 'Worker Details' : 'Account details'}
                    </DialogTitle>
                    <DialogDescription className="sr-only">
                        Profile information, verification and existing account
                        actions.
                    </DialogDescription>
                    <AccountIdentity
                        account={account}
                        roleLabel={roleLabel}
                        heading="h3"
                    />
                    <AccountStatusBadges
                        status={account.account_status}
                        verified={verified}
                    />
                    {worker && (
                        <WorkerProfileTabs
                            accountId={account.user_id}
                            value={tab}
                            onChange={onTabChange}
                        />
                    )}
                </DialogHeader>
                <div className="account-dialog-scroll min-h-0 space-y-4 overflow-y-auto p-1">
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
                        <AccountPersonalDetails account={account} />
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
                                    Qualifications are managed through the
                                    assigned Supervisor's Zone Staff view.
                                </p>
                            )}
                        </div>
                    )}
                    {actions}
                </div>
            </DialogContent>
        </Dialog>
    );
}
