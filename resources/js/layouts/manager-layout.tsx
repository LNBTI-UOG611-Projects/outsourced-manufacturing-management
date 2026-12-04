import type { PropsWithChildren } from 'react';
import { managerNavigation } from '@/components/application/manager-navigation';
import ApplicationLayout from '@/layouts/application-layout';
export default function ManagerLayout({ children }: PropsWithChildren) {
    return (
        <ApplicationLayout navigation={managerNavigation}>
            {children}
        </ApplicationLayout>
    );
}
