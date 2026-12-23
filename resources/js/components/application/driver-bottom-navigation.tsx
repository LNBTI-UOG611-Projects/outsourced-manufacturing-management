import { Link, usePage } from '@inertiajs/react';
import { House, PackageCheck } from 'lucide-react';
import { cn } from '@/lib/utils';
import { dashboard } from '@/routes/driver';
import { index as handovers } from '@/routes/driver/stock-route';

export default function DriverBottomNavigation() {
    const { url } = usePage();
    const path = url.split(/[?#]/)[0];
    const tabs = [
        { title: 'Home', href: dashboard.url(), icon: House },
        { title: 'Handovers', href: handovers.url(), icon: PackageCheck },
    ];
    return (
        <nav
            aria-label="Driver navigation"
            className="fixed inset-x-0 bottom-0 z-30 border-t border-white/10 bg-[#0f2340] px-3 pt-2 pb-[max(0.5rem,env(safe-area-inset-bottom))] text-white"
        >
            <div className="mx-auto grid w-full max-w-3xl grid-cols-2 gap-3">
                {tabs.map((tab) => (
                    <Link
                        key={tab.title}
                        href={tab.href}
                        aria-current={path === tab.href ? 'page' : undefined}
                        className={cn(
                            'flex min-h-14 min-w-0 flex-col items-center justify-center gap-1 rounded-xl px-2 text-xs font-medium focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white',
                            path === tab.href
                                ? 'bg-white/15 text-white'
                                : 'text-white/70 hover:bg-white/10',
                        )}
                    >
                        <tab.icon aria-hidden="true" className="size-5" />
                        {tab.title}
                    </Link>
                ))}
            </div>
        </nav>
    );
}
