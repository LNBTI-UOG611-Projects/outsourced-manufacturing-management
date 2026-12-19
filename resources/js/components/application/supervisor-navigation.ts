import {
    Bell,
    CalendarCheck,
    CalendarDays,
    CalendarOff,
    ClipboardList,
    History,
    LayoutDashboard,
    MapPinned,
    Package,
    PackageCheck,
    Route,
    Truck,
    UserRound,
    UsersRound,
    Wrench,
} from 'lucide-react';
import { dashboard } from '@/routes/supervisor';
import { index as stockDispatch } from '@/routes/supervisor/stock-dispatch';
import { index as stockHistory } from '@/routes/supervisor/stock-history';
import { index as weeklyStock } from '@/routes/supervisor/weekly-stock';
import { index as journeys } from '@/routes/supervisor/journeys';
import { index as routes } from '@/routes/supervisor/routes';
import { index as vehicles } from '@/routes/supervisor/vehicles';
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
        ],
    },
    {
        label: 'Workforce & Production',
        items: [
            { title: 'Workers & Capacity', icon: UsersRound },
            { title: 'Weekly Stock', href: weeklyStock.url(), icon: Package },
            { title: 'Net Progress', icon: ClipboardList },
        ],
    },
    {
        label: 'Distribution',
        items: [
            { title: 'Routes & Stops', href: routes.url(), icon: Route },
            { title: 'Vehicles & Drivers', href: vehicles.url(), icon: Truck },
            {
                title: 'Journey Assignments',
                href: journeys.url(),
                icon: CalendarDays,
            },
            { title: 'Live GPS Tracking', icon: MapPinned },
            {
                title: 'Stock Dispatch',
                href: stockDispatch.url(),
                icon: PackageCheck,
            },
            { title: 'Stock History', href: stockHistory.url(), icon: History },
        ],
    },
    {
        label: 'Requests',
        items: [
            { title: 'Worker Availability', icon: CalendarCheck },
            { title: 'Driver Leave', icon: CalendarOff },
            { title: 'Equipment Requests', icon: Wrench },
        ],
    },
    { label: 'Communication', items: [{ title: 'Notifications', icon: Bell }] },
    {
        label: 'Account',
        items: [{ title: 'My Profile', href: profile.url(), icon: UserRound }],
    },
];
