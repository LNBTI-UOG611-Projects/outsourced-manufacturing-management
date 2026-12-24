import BusinessClockBanner from '@/components/application/business-clock-banner';
import type { PropsWithChildren } from 'react';
import { supervisorNavigation } from '@/components/application/supervisor-navigation';
import ApplicationLayout from '@/layouts/application-layout';
export default function SupervisorLayout({ children }: PropsWithChildren) {
    return (
        <ApplicationLayout navigation={supervisorNavigation}>
            <BusinessClockBanner />
            {children}
        </ApplicationLayout>
    );
}
