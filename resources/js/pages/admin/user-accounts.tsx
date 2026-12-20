import AccountManagement, {
    type AccountManagementProps,
} from '@/components/accounts/account-management';

export default function UserAccounts(props: AccountManagementProps) {
    return <AccountManagement {...props} />;
}
