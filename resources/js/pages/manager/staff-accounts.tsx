import AccountManagement, {
    type AccountManagementProps,
} from '@/components/accounts/account-management';

export default function StaffAccounts(props: AccountManagementProps) {
    return <AccountManagement {...props} scope="manager" />;
}
