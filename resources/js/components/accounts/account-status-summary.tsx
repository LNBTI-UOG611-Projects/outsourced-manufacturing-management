import {
    AccountFilterChip,
    type DirectoryCounts,
} from '@/components/accounts/account-filter-chips';
import VerificationIcon from '@/components/accounts/verification-icon';

const statuses = [
    { value: '', label: 'All Users', key: 'all' },
    { value: 'verified', label: 'Verified', key: 'verified' },
    { value: 'not_verified', label: 'Not Verified', key: 'not_verified' },
    { value: 'active', label: 'Active', key: 'active' },
    { value: 'deactivated', label: 'Deactivated', key: 'deactivated' },
];

export default function AccountStatusSummary({
    counts,
    status,
    loading,
    onStatus,
}: {
    counts: DirectoryCounts;
    status: string;
    loading: boolean;
    onStatus: (value: string) => void;
}) {
    return (
        <div
            role="group"
            aria-label="Filter accounts by status"
            className="flex flex-wrap gap-2 xl:flex-nowrap"
        >
            {statuses.map((item) => (
                <AccountFilterChip
                    key={item.key}
                    label={item.label}
                    count={counts.statuses[item.key] ?? 0}
                    selected={status === item.value}
                    disabled={loading}
                    onClick={() => onStatus(item.value)}
                    className="flex-1 justify-center whitespace-nowrap"
                    icon={
                        item.value === 'verified' ||
                        item.value === 'not_verified' ? (
                            <VerificationIcon
                                verified={item.value === 'verified'}
                            />
                        ) : undefined
                    }
                />
            ))}
        </div>
    );
}
