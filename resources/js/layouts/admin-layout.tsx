import type { PropsWithChildren } from 'react';
import { adminNavigation } from '@/components/application/admin-navigation';
import ApplicationLayout from '@/layouts/application-layout';
export default function AdminLayout({ children }: PropsWithChildren) {
    return (
        <ApplicationLayout navigation={adminNavigation}>
            {children}
        </ApplicationLayout>
    );
}
