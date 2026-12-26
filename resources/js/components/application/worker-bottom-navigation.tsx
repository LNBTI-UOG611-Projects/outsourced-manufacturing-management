import { Link, usePage } from '@inertiajs/react';
import { House, PackageCheck, Hammer } from 'lucide-react';
import { cn } from '@/lib/utils';
import { dashboard } from '@/routes/worker';
export default function WorkerBottomNavigation() {
    const path = usePage().url.split('?')[0];
    return (
        <nav
            aria-label="Worker navigation"
            className="fixed inset-x-0 bottom-0 z-30 border-t border-white/10 bg-[#0f2340] px-2 pt-2 pb-[max(0.5rem,env(safe-area-inset-bottom))] text-white"
        >
            <div className="mx-auto grid w-full max-w-3xl grid-cols-3 gap-1">
                {[
                    {
                        title: 'Home',
                        href: dashboard.url(),
                        icon: House,
                        active: path === dashboard.url(),
                    },
                    {
                        title: 'Stock Custody',
                        href: '/worker/stock-custody',
                        icon: PackageCheck,
                        active: path === '/worker/stock-custody',
                    },
                    {
                        title: 'My NETs',
                        href: '/worker/my-nets',
                        icon: Hammer,
                        active:
                            path === '/worker/my-nets' ||
                            path.startsWith('/worker/weekly-stock'),
                    },
                ].map((item) => (
                    <Link
                        key={item.href}
                        href={item.href}
                        aria-current={item.active ? 'page' : undefined}
                        className={cn(
                            'flex min-h-14 min-w-0 flex-col items-center justify-center gap-1 rounded-lg px-2 text-xs font-medium transition-colors hover:bg-white/10 hover:text-white focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white',
                            item.active
                                ? 'bg-white/15 text-white'
                                : 'text-white/70',
                        )}
                    >
                        <item.icon aria-hidden="true" className="size-5" />
                        {item.title}
                    </Link>
                ))}
            </div>
        </nav>
    );
}
