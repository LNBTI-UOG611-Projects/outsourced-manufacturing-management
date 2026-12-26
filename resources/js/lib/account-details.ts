import type { Account } from '@/types/accounts';

export type AccountDetailField = {
    label: string;
    value: string | number | null | undefined;
    badge?: { label: string; tone: 'positive' | 'negative' | 'warning' };
};

export function accountDetailFields(account: Account): AccountDetailField[] {
    const common: AccountDetailField[] = [
        { label: 'Contact number', value: account.contact_no },
        { label: 'NIC', value: account.nic },
        { label: 'Description', value: account.description },
    ];
    const roleFields: Record<string, AccountDetailField[]> = {
        outside_worker: [
            { label: 'Zone', value: account.worker_zone_name },
            { label: 'Address', value: account.address },
            { label: 'Latitude', value: account.latitude },
            { label: 'Longitude', value: account.longitude },
        ],
        delivery_staff: [
            { label: 'Zone', value: account.driver_zone_name },
            { label: 'Driving licence', value: account.licence_no },
            {
                label: 'Vehicle',
                value: account.vehicle_number,
                ...(account.vehicle_status
                    ? {
                          badge: {
                              label:
                                  account.vehicle_status === 'available'
                                      ? 'Available'
                                      : 'Unavailable',
                              tone:
                                  account.vehicle_status === 'available'
                                      ? ('positive' as const)
                                      : ('negative' as const),
                          },
                      }
                    : {}),
            },
        ],
        supervisor: [
            {
                label: 'Assigned zone',
                value:
                    account.supervisor_zone_name === null
                        ? 'Unassigned'
                        : account.supervisor_zone_name,
            },
        ],
        manager: [],
        admin: [],
    };
    return [
        ...(account.role !== 'admin'
            ? [{ label: 'Employee code', value: account.employee_code }]
            : []),
        ...common,
        ...(roleFields[account.role] ?? []),
        {
            label: 'Security level',
            value: null,
            badge: {
                label: account.two_factor_enabled
                    ? 'Good - 2FA enabled'
                    : 'Needs attention - 2FA off',
                tone: account.two_factor_enabled ? 'positive' : 'warning',
            },
        },
        {
            label: 'Onboarding',
            value:
                account.role === 'admin'
                    ? 'Not required'
                    : account.profile_state === 'complete'
                      ? 'Completed'
                      : 'Pending',
        },
    ];
}

export function formatAccountDetail(
    value: AccountDetailField['value'],
): string {
    return value === null || value === undefined || String(value).trim() === ''
        ? 'Not provided'
        : String(value);
}
