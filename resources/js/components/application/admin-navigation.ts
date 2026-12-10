import {
    Bell,
    Truck,
    History,
    LayoutDashboard,
    LockKeyhole,
    Settings,
    ShieldCheck,
    UserRound,
    Users,
} from 'lucide-react';
import type { ApplicationNavigationGroup } from '@/types/application-navigation';
import {
    accounts,
    audit,
    dashboard,
    notifications,
    roles,
    settings,
} from '@/routes/admin';
import { index as vehicles } from '@/routes/admin/vehicles';
import { edit as profile } from '@/routes/profile';
import { edit as security } from '@/routes/security';

export const adminNavigation: ApplicationNavigationGroup[] = [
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
        label: 'Administration',
        items: [
            { title: 'Vehicles', href: vehicles.url(), icon: Truck },
            { title: 'User Accounts', href: accounts.url(), icon: Users },
            { title: 'Roles & Access', href: roles.url(), icon: ShieldCheck },
            { title: 'System Settings', href: settings.url(), icon: Settings },
            { title: 'Audit History', href: audit.url(), icon: History },
        ],
    },
    {
        label: 'Communication',
        items: [
            { title: 'Notifications', href: notifications.url(), icon: Bell },
        ],
    },
    {
        label: 'Account',
        items: [
            { title: 'My Profile', href: profile.url(), icon: UserRound },
            { title: 'Security', href: security.url(), icon: LockKeyhole },
        ],
    },
];
