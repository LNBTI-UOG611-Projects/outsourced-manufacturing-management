import {
    Bell,
    ChartNoAxesCombined,
    Factory,
    FileSignature,
    History,
    LayoutDashboard,
    LockKeyhole,
    MapPinned,
    Package,
    ReceiptText,
    Route,
    Truck,
    UserRound,
    UsersRound,
    Wallet,
} from 'lucide-react';
import { dashboard } from '@/routes/manager';
import { index as netTypes } from '@/routes/manager/net-types';
import { index as stockDispatch } from '@/routes/manager/stock-dispatch';
import { index as stockHistory } from '@/routes/manager/stock-history';
import { edit as profile } from '@/routes/profile';
import { edit as security } from '@/routes/security';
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
            { title: 'Supervisors & Zones', icon: UsersRound },
            { title: 'Production Overview', icon: Factory },
            { title: 'Net Types', href: netTypes.url(), icon: Package },
            {
                title: 'Stock Distribution',
                href: stockDispatch.url(),
                icon: Truck,
            },
            { title: 'Stock History', href: stockHistory.url(), icon: History },
            { title: 'Live Route Monitoring', icon: MapPinned },
        ],
    },
    {
        label: 'Finance',
        items: [
            { title: 'Monthly Earnings', icon: Wallet },
            { title: 'Driver Agreements', icon: FileSignature },
            { title: 'Distance Approvals', icon: Route },
            { title: 'Payment Records', icon: ReceiptText },
        ],
    },
    {
        label: 'Monitoring',
        items: [
            { title: 'Reports', icon: ChartNoAxesCombined },
            { title: 'Notifications', icon: Bell },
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
