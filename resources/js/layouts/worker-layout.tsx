import AccountVerificationWarning from '@/components/account-verification-warning';
import BusinessClockBanner from '@/components/application/business-clock-banner';
import { usePage } from '@inertiajs/react';
import { Bell, UserRound } from 'lucide-react';
import { useState, type PropsWithChildren } from 'react';
import whiteLogo from '@/assets/brand/white_logo.svg';
import WorkerBottomNavigation from '@/components/application/worker-bottom-navigation';
import WorkerMoreMenu from '@/components/application/worker-more-menu';
import { edit as profile } from '@/routes/profile';
import { edit as security } from '@/routes/security';
export default function WorkerLayout({ children }: PropsWithChildren) {
    const [moreOpen, setMoreOpen] = useState(false);
    const [notifications, setNotifications] = useState(false);
    const { url } = usePage();
    const path = url.split('?')[0];
    const title =
        path === profile.url()
            ? 'My Profile'
            : path === security.url()
              ? 'Security'
              : path === '/worker/stock-custody'
                ? 'Stock Custody'
                : path === '/worker/weekly-capacity-requests'
                  ? 'Weekly Capacity Requests'
                  : path === '/worker/my-nets'
                    ? 'My NETs'
                    : 'Worker workspace';
    const openMore = () => {
        setNotifications(false);
        setMoreOpen(true);
    };
    const openNotifications = () => {
        setNotifications(true);
        setMoreOpen(true);
    };
    return (
        <div className="application-shell min-h-dvh min-w-0 bg-background text-foreground">
            <header className="sticky top-0 z-20 bg-[#0f2340] pt-[env(safe-area-inset-top)] text-white">
                <div className="mx-auto flex min-h-18 w-full max-w-3xl items-center justify-between gap-4 px-4 sm:px-6">
                    <div className="min-w-0 py-3">
                        <img
                            src={whiteLogo}
                            alt="IOMDMS"
                            width={1588}
                            height={301}
                            className="h-auto w-40 max-w-full object-contain"
                        />
                        <p className="mt-1 text-xs text-white/70">{title}</p>
                    </div>
                    <div className="flex shrink-0 items-center gap-1">
                        <button
                            type="button"
                            onClick={openMore}
                            aria-label="My account"
                            className="flex size-11 items-center justify-center rounded-lg hover:bg-white/10 focus-visible:outline-2 focus-visible:outline-white"
                        >
                            <UserRound className="size-5" aria-hidden="true" />
                        </button>
                        <button
                            type="button"
                            onClick={openNotifications}
                            aria-label="Notifications"
                            aria-haspopup="dialog"
                            aria-controls="worker-more-menu"
                            className="flex size-11 shrink-0 items-center justify-center rounded-lg text-white/85 hover:bg-white/10 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white"
                        >
                            <Bell aria-hidden="true" className="size-5" />
                        </button>
                    </div>
                </div>
            </header>
            <main
                id="worker-content"
                className="mx-auto w-full max-w-3xl min-w-0 px-4 pt-6 pb-[calc(6rem_+_env(safe-area-inset-bottom))] sm:px-6"
            >
                <AccountVerificationWarning />
                <BusinessClockBanner compact />
                {children}
            </main>
            <WorkerBottomNavigation />
            <WorkerMoreMenu
                open={moreOpen}
                notifications={notifications}
                onOpenChange={setMoreOpen}
                onNotifications={openNotifications}
            />
        </div>
    );
}
