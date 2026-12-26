import {
    LayoutDashboard,
    MapPinned,
    Package,
    UserRound,
    UsersRound,
} from 'lucide-react';
import { dashboard } from '@/routes/manager';
import { index as netTypes } from '@/routes/manager/net-types';
import { index as staffAccounts } from '@/routes/manager/staff-accounts';
import { index as zones } from '@/routes/manager/zones';
import { edit as profile } from '@/routes/profile';
import type { ApplicationNavigationGroup } from '@/types/application-navigation';
export const managerNavigation: ApplicationNavigationGroup[] = [
    {
        label: 'Workspace',
        items: [
            {
                title: 'Dashboard',
                href: dashboard.url(),
                icon: LayoutDashboard,
            },
        ],
    },
    {
        label: 'Operations',
        items: [
            {
                title: 'Company Staff Account',
                href: staffAccounts.url(),
                icon: UsersRound,
            },
            { title: 'Zone Management', href: zones.url(), icon: MapPinned },
            { title: 'Net Types', href: netTypes.url(), icon: Package },
        ],
    },
    {
        label: 'Account',
        items: [{ title: 'My Profile', href: profile.url(), icon: UserRound }],
    },
];
