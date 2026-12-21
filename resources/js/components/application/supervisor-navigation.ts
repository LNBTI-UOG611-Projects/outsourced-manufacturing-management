import {
    ClipboardList,
    LayoutDashboard,
    Package,
    PackageCheck,
    Route,
    UsersRound,
} from 'lucide-react';
import { dashboard } from '@/routes/supervisor';
import { index as qualificationsCapacity } from '@/routes/supervisor/qualifications-capacity';
import { index as zoneStaff } from '@/routes/supervisor/zone-staff';
import { index as stockAssignment } from '@/routes/supervisor/stock-assignment';
import { index as routeAssignment } from '@/routes/supervisor/route-assignment';
import { index as stockCustody } from '@/routes/supervisor/stock-custody';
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
            { title: 'Zone Staff', href: zoneStaff.url(), icon: UsersRound },
            {
                title: 'Stock Assignment',
                href: stockAssignment.url(),
                icon: Package,
            },
            {
                title: 'Route Assignment',
                href: routeAssignment.url(),
                icon: Route,
            },
            {
                title: 'Stock Custody',
                href: stockCustody.url(),
                icon: PackageCheck,
            },
            {
                title: 'Qualifications & Capacity',
                href: qualificationsCapacity.url(),
                icon: ClipboardList,
            },
        ],
    },
];
