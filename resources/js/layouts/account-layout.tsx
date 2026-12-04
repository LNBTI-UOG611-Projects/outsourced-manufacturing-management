import { usePage } from '@inertiajs/react';
import type { PropsWithChildren } from 'react';
import WorkerLayout from '@/layouts/worker-layout';
import DriverLayout from '@/layouts/driver-layout';
import SupervisorLayout from '@/layouts/supervisor-layout';
import ManagerLayout from '@/layouts/manager-layout';
import AdminLayout from '@/layouts/admin-layout';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
export default function AccountLayout({ children }: PropsWithChildren) {
    const { auth } = usePage().props;
    if (auth.user.role === 'outside_worker') {
        return (
            <WorkerLayout>
                <div className="space-y-8">{children}</div>
            </WorkerLayout>
        );
    }
    if (auth.user.role === 'delivery_staff') {
        return (
            <DriverLayout>
                <div className="space-y-8">{children}</div>
            </DriverLayout>
        );
    }
    if (auth.user.role === 'supervisor') {
        return (
            <SupervisorLayout>
                <div className="max-w-3xl space-y-8 rounded-xl border border-border bg-background p-5 md:p-8">
                    {children}
                </div>
            </SupervisorLayout>
        );
    }
    if (auth.user.role === 'manager') {
        return (
            <ManagerLayout>
                <div className="max-w-3xl space-y-8 rounded-xl border border-border bg-background p-5 md:p-8">
                    {children}
                </div>
            </ManagerLayout>
        );
    }
    if (auth.user.role === 'admin') {
        return (
            <AdminLayout>
                <div className="max-w-3xl space-y-8 rounded-xl border border-border bg-background p-5 md:p-8">
                    {children}
                </div>
            </AdminLayout>
        );
    }
    return (
        <AppLayout>
            <SettingsLayout>{children}</SettingsLayout>
        </AppLayout>
    );
}
