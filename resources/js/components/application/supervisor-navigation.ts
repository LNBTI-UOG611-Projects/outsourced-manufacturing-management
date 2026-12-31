import { index as capacityRequests } from '@/routes/supervisor/weekly-capacity-requests';
import {
    LayoutDashboard,
    CalendarDays,
    Package,
    PackageCheck,
    Route,
    UserRound,
    UsersRound,
} from 'lucide-react';
import { dashboard } from '@/routes/supervisor';
import { index as zoneStaff } from '@/routes/supervisor/zone-staff';
import { index as stockAssignment } from '@/routes/supervisor/stock-assignment';
import { index as routeAssignment } from '@/routes/supervisor/route-assignment';
import { index as stockCustody } from '@/routes/supervisor/stock-custody';
import { edit as profile } from '@/routes/profile';
import type { ApplicationNavigationGroup } from '@/types/application-navigation';

export const supervisorNavigation: ApplicationNavigationGroup[] = [
    {
        label: 'Workspace',
        items: [
            {
                title: 'Dashboard',
                href: dashboard.url(),
                icon: LayoutDashboard,
            },
            {
                title: 'Capacity Requests',
                href: capacityRequests.url(),
                icon: CalendarDays,
            },
            { title: 'Zone Staff', href: zoneStaff.url(), icon: UsersRound },
            {
                title: 'Weekly Stocks',
                href: stockAssignment.url(),
                icon: Package,
            },
            {
                title: 'Weekly Routes',
                href: routeAssignment.url(),
                icon: Route,
            },
            {
                title: 'Stock Custody',
                href: stockCustody.url(),
                icon: PackageCheck,
            },
        ],
    },
    {
        label: 'Account',
        items: [{ title: 'My Profile', href: profile.url(), icon: UserRound }],
    },
];
