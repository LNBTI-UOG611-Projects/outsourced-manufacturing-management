import { Link, usePage } from '@inertiajs/react';
import {
    Bell,
    CalendarOff,
    LockKeyhole,
    LogOut,
    UserRound,
} from 'lucide-react';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetTitle,
} from '@/components/ui/sheet';
import { cn } from '@/lib/utils';
import { logout } from '@/routes';
import { edit as profile } from '@/routes/profile';
import { edit as security } from '@/routes/security';

type Props = {
    open: boolean;
    notifications: boolean;
    onOpenChange: (open: boolean) => void;
    onNotifications: () => void;
};
export default function DriverMoreMenu({
    open,
    notifications,
    onOpenChange,
    onNotifications,
}: Props) {
    const { url } = usePage();
    const itemClass =
        'flex min-h-12 w-full items-center gap-3 rounded-lg px-3 py-3 text-sm font-medium focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-blue';
    return (
        <Sheet open={open} onOpenChange={onOpenChange}>
            <SheetContent
                id="driver-more-menu"
                side="bottom"
                className="application-shell mx-auto max-h-[85dvh] w-full max-w-3xl gap-0 overflow-y-auto rounded-t-2xl border-0 bg-ash-50 p-5 pb-[max(1.25rem,env(safe-area-inset-bottom))] text-soft-black sm:p-6"
            >
                <SheetTitle className="pr-12 text-xl text-soft-black">
                    {notifications ? 'Notifications' : 'More'}
                </SheetTitle>
                <SheetDescription className="mt-2 text-sm text-ash-500">
                    {notifications
                        ? 'Notifications will be available here once implemented.'
                        : 'Workspace and personal account options.'}
                </SheetDescription>
                {notifications ? (
                    <div className="flex min-h-32 items-center justify-center gap-3 text-sm text-ash-500">
                        <Bell aria-hidden="true" className="size-5" />
                        Coming soon
                    </div>
                ) : (
                    <div className="mt-5 space-y-5">
                        <section aria-labelledby="driver-workspace-group">
                            <h2
                                id="driver-workspace-group"
                                className="mb-2 px-3 text-xs font-semibold tracking-wide text-ash-500 uppercase"
                            >
                                Workspace
                            </h2>
                            <button
                                type="button"
                                aria-disabled="true"
                                className={cn(
                                    itemClass,
                                    'cursor-default text-ash-400',
                                )}
                            >
                                <CalendarOff
                                    aria-hidden="true"
                                    className="size-5"
                                />
                                Leave Requests
                                <span className="ml-auto text-xs">
                                    Coming soon
                                </span>
                            </button>
                            <button
                                type="button"
                                onClick={onNotifications}
                                className={cn(
                                    itemClass,
                                    'text-brand-blue hover:bg-brand-blue-light',
                                )}
                            >
                                <Bell aria-hidden="true" className="size-5" />
                                Notifications
                            </button>
                        </section>
                        <section aria-labelledby="driver-account-group">
                            <h2
                                id="driver-account-group"
                                className="mb-2 px-3 text-xs font-semibold tracking-wide text-ash-500 uppercase"
                            >
                                Account
                            </h2>
                            {[
                                {
                                    title: 'My Profile',
                                    route: profile(),
                                    icon: UserRound,
                                },
                                {
                                    title: 'Security',
                                    route: security(),
                                    icon: LockKeyhole,
                                },
                            ].map((item) => (
                                <Link
                                    key={item.title}
                                    href={item.route}
                                    onClick={() => onOpenChange(false)}
                                    aria-current={
                                        url.split('?')[0] === item.route.url
                                            ? 'page'
                                            : undefined
                                    }
                                    className={cn(
                                        itemClass,
                                        'text-brand-blue hover:bg-brand-blue-light',
                                        url.split('?')[0] === item.route.url &&
                                            'bg-brand-blue-light',
                                    )}
                                >
                                    <item.icon
                                        aria-hidden="true"
                                        className="size-5"
                                    />
                                    {item.title}
                                </Link>
                            ))}
                            <Link
                                href={logout()}
                                as="button"
                                onClick={() => onOpenChange(false)}
                                className={cn(
                                    itemClass,
                                    'mt-2 bg-brand-red-light text-brand-red hover:bg-brand-red-light/80',
                                )}
                            >
                                <LogOut aria-hidden="true" className="size-5" />
                                Logout
                            </Link>
                        </section>
                    </div>
                )}
            </SheetContent>
        </Sheet>
    );
}
