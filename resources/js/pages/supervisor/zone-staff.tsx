import AccountManagement, {
    type AccountManagementProps,
} from '@/components/accounts/account-management';
import WorkerQualifications from '@/components/accounts/worker-qualifications';

export default function ZoneStaff(props: AccountManagementProps) {
    return (
        <AccountManagement
            {...props}
            scope="supervisor"
            renderWorkerQualifications={(account) => (
                <WorkerQualifications key={account.user_id} worker={account} />
            )}
        />
    );
}
