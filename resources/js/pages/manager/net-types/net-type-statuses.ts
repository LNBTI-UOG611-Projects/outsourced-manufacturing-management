export const netTypeStatuses = {
    active: {
        label: 'Active',
        badge: 'border-green-200 bg-green-50 text-green-800',
    },
    inactive: {
        label: 'Inactive',
        badge: 'border-amber-200 bg-amber-50 text-amber-800',
    },
    discontinued: {
        label: 'Discontinued',
        badge: 'border-ash-200 bg-ash-100 text-ash-700',
    },
};

export type NetTypeStatus = keyof typeof netTypeStatuses;
