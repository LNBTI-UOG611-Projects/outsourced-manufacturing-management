import AccountVerificationWarning from '@/components/account-verification-warning';
import { useState, useSyncExternalStore, type PropsWithChildren } from 'react';
import type { ApplicationNavigationGroup } from '@/types/application-navigation';
import { cn } from '@/lib/utils';
import ApplicationRail from '@/components/application/application-rail';
import ApplicationSidebar from '@/components/application/application-sidebar';
import LargerScreenRequired from '@/components/application/larger-screen-required';
import TabletTaskbar from '@/components/application/tablet-taskbar';

function subscribeViewport(onChange: () => void): () => void {
    const tablet = window.matchMedia('(min-width: 768px)');
    const desktop = window.matchMedia('(min-width: 1280px)');
    tablet.addEventListener('change', onChange);
    desktop.addEventListener('change', onChange);
    return () => {
        tablet.removeEventListener('change', onChange);
        desktop.removeEventListener('change', onChange);
    };
}
function viewportSize(): 'mobile' | 'tablet' | 'desktop' {
    return window.innerWidth >= 1280
        ? 'desktop'
        : window.innerWidth >= 768
          ? 'tablet'
          : 'mobile';
}

type Props = PropsWithChildren<{ navigation: ApplicationNavigationGroup[] }>;
export default function ApplicationLayout({ children, navigation }: Props) {
    const viewport = useSyncExternalStore(
        subscribeViewport,
        viewportSize,
        () => 'mobile',
    );
    const [desktopOpen, setDesktopOpen] = useState(true);
    if (viewport === 'mobile') {
        return <LargerScreenRequired />;
    }
    return (
        <div
            data-sidebar={desktopOpen ? 'open' : 'closed'}
            className="group/application application-shell flex min-h-dvh min-w-0 bg-background text-foreground"
        >
            <a
                href="#application-content"
                className="sr-only fixed top-2 left-2 z-[100] rounded bg-background p-3 text-foreground focus:not-sr-only"
            >
                Skip to content
            </a>
            <aside
                id="application-sidebar"
                className={cn(
                    'sticky top-0 z-30 hidden h-dvh shrink-0 overflow-hidden bg-[#0f2340] transition-[width] duration-200 ease-in-out motion-reduce:transition-none xl:block',
                    desktopOpen ? 'w-64' : 'w-16',
                )}
            >
                <div
                    inert={!desktopOpen}
                    className={cn(
                        'absolute inset-y-0 left-0 w-64 transition-opacity duration-150 motion-reduce:transition-none',
                        desktopOpen
                            ? 'visible opacity-100'
                            : 'invisible opacity-0',
                    )}
                >
                    <ApplicationSidebar
                        navigation={navigation}
                        onToggle={() => setDesktopOpen(false)}
                    />
                </div>
                <div
                    inert={desktopOpen}
                    className={cn(
                        'absolute inset-y-0 left-0 w-16 transition-opacity duration-150 motion-reduce:transition-none',
                        desktopOpen
                            ? 'invisible opacity-0'
                            : 'visible opacity-100',
                    )}
                >
                    <ApplicationRail
                        navigation={navigation}
                        onExpand={() => setDesktopOpen(true)}
                    />
                </div>
            </aside>
            {viewport === 'tablet' && <TabletTaskbar navigation={navigation} />}
            <div className="flex min-h-0 min-w-0 flex-1 flex-col">
                <main
                    id="application-content"
                    tabIndex={-1}
                    className={cn(
                        'w-full min-w-0 flex-1 px-5 py-4 outline-none md:px-6 xl:px-8',
                        viewport === 'tablet' &&
                            'md:pb-[calc(6rem_+_env(safe-area-inset-bottom))]',
                        viewport === 'tablet' &&
                            navigation.flatMap((group) => group.items).length >
                                11 &&
                            'md:pb-[calc(9rem_+_env(safe-area-inset-bottom))] lg:pb-[calc(6rem_+_env(safe-area-inset-bottom))]',
                    )}
                >
                    <AccountVerificationWarning />
                    {children}
                </main>
            </div>
        </div>
    );
}
