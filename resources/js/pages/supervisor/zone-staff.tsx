import AccountManagement, {
    type AccountManagementProps,
} from '@/components/accounts/account-management';

export default function ZoneStaff(props: AccountManagementProps) {
    return <AccountManagement {...props} scope="supervisor" />;
}
