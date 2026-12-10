import { createInertiaApp } from '@inertiajs/react';
import { Toaster } from '@/components/ui/sonner';
import { TooltipProvider } from '@/components/ui/tooltip';
import { initializeAuthenticationHistory } from '@/lib/authentication-history';
import { initializeTheme } from '@/hooks/use-appearance';
import AppLayout from '@/layouts/app-layout';
import WorkerLayout from '@/layouts/worker-layout';
import DriverLayout from '@/layouts/driver-layout';
import SupervisorLayout from '@/layouts/supervisor-layout';
import ManagerLayout from '@/layouts/manager-layout';
import AdminLayout from '@/layouts/admin-layout';
import AccountLayout from '@/layouts/account-layout';
import AuthLayout from '@/layouts/auth-layout';

const appName = import.meta.env.VITE_APP_NAME || 'Laravel';

initializeAuthenticationHistory();

void createInertiaApp({
    title: (title) => (title ? `${title} - ${appName}` : appName),
    layout: (name) => {
        switch (true) {
            case name === 'welcome':
            case name === 'distribution-spike':
                return null;
            case name.startsWith('auth/'):
                return AuthLayout;
            case name.startsWith('worker/'):
                return WorkerLayout;
            case name.startsWith('driver/'):
                return DriverLayout;
            case name.startsWith('supervisor/'):
                return SupervisorLayout;
            case name.startsWith('manager/'):
                return ManagerLayout;
            case name.startsWith('admin/'):
                return AdminLayout;
            case name.startsWith('settings/'):
                return AccountLayout;
            default:
                return AppLayout;
        }
    },
    strictMode: true,
    withApp(app) {
        return (
            <TooltipProvider delayDuration={0}>
                {app}
                <Toaster />
            </TooltipProvider>
        );
    },
    progress: {
        color: '#4B5563',
    },
});

// This will set light / dark mode on load...
initializeTheme();
