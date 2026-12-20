import { Link, usePage } from '@inertiajs/react';
import { House, Menu, PackageCheck, Route, Wallet } from 'lucide-react';
import { cn } from '@/lib/utils';
import { dashboard } from '@/routes/driver';
import { index as routes } from '@/routes/driver/routes';
import { index as stockRoute } from '@/routes/driver/stock-route';
export default function DriverBottomNavigation({
    moreOpen,
    onMore,
}: {
    moreOpen: boolean;
    onMore: () => void;
}) {
    const { url } = usePage();
    const path = url.split('?')[0];
    const home = path === dashboard.url();
    const route = path === routes.url() || path.startsWith(routes.url() + '/');
    const itemClass =
        'flex min-h-14 min-w-0 flex-col items-center justify-center gap-1 rounded-lg px-1 text-[11px] font-medium focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white';
    return (
        <nav
            aria-label="Driver navigation"
            className="fixed inset-x-0 bottom-0 z-30 border-t border-white/10 bg-[#0f2340] px-2 pt-2 pb-[max(0.5rem,env(safe-area-inset-bottom))] text-white"
        >
            <div className="mx-auto grid w-full max-w-3xl grid-cols-5 gap-1">
                <Link
                    href={dashboard()}
                    aria-current={home && !moreOpen ? 'page' : undefined}
                    className={cn(
                        itemClass,
                        home && !moreOpen
                            ? 'bg-white/15 text-white'
                            : 'text-white/70',
                    )}
                >
                    <House aria-hidden="true" className="size-5" />
                    Home
                </Link>
                <Link
                    href={routes()}
                    aria-current={route && !moreOpen ? 'page' : undefined}
                    className={cn(
                        itemClass,
                        route && !moreOpen
                            ? 'bg-white/15 text-white'
                            : 'text-white/70',
                    )}
                >
                    <Route aria-hidden="true" className="size-5" />
                    Route
                </Link>
                {[
                    {
                        title: 'Handovers',
                        icon: PackageCheck,
                        href: stockRoute.url() + '#stock-batches',
                    },
                    { title: 'Earnings', icon: Wallet, href: null },
                ].map((item) =>
                    item.href ? (
                        <Link
                            key={item.title}
                            href={item.href}
                            className={cn(
                                itemClass,
                                url.split('?')[0] === item.href
                                    ? 'bg-white/15 text-white'
                                    : 'text-white/70',
                            )}
                        >
                            <item.icon aria-hidden="true" className="size-5" />
                            {item.title}
                        </Link>
                    ) : (
                        <button
                            key={item.title}
                            type="button"
                            aria-disabled="true"
                            aria-label={`${item.title} ? Coming soon`}
                            className={cn(
                                itemClass,
                                'cursor-default text-white/45',
                            )}
                        >
                            <item.icon aria-hidden="true" className="size-5" />
                            {item.title}
                        </button>
                    ),
                )}
                <button
                    type="button"
                    onClick={onMore}
                    aria-haspopup="dialog"
                    aria-expanded={moreOpen}
                    aria-controls="driver-more-menu"
                    className={cn(
                        itemClass,
                        moreOpen ? 'bg-white/15 text-white' : 'text-white/70',
                    )}
                >
                    <Menu aria-hidden="true" className="size-5" />
                    More
                </button>
            </div>
        </nav>
    );
}
