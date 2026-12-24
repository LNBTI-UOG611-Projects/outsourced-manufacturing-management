import { Link, usePage } from '@inertiajs/react';
import { House, PackageCheck, Route, LoaderCircle } from 'lucide-react';
import { useRef, useState } from 'react';
import {
    driverNavigationHref,
    driverSelectionKey,
} from '@/lib/driver-navigation';
import { cn } from '@/lib/utils';

export default function DriverBottomNavigation() {
    const { url, props } = usePage<{ auth: { user: { user_id: string } } }>();
    const pending = useRef<string | null>(null);
    const [loading, setLoading] = useState<string | null>(null);
    const [failure, setFailure] = useState('');
    let stored: unknown = null;
    try {
        if (typeof window !== 'undefined')
            stored = JSON.parse(
                sessionStorage.getItem(
                    driverSelectionKey(props.auth.user.user_id),
                ) ?? 'null',
            );
    } catch {
        /* Ignore unavailable storage. */
    }
    const path = url.split(/[?#]/)[0];
    const tabs = [
        { title: 'Home', path: '/driver/dashboard', icon: House },
        { title: 'Routes', path: '/driver/routes', icon: Route },
        { title: 'Handovers', path: '/driver/stock-route', icon: PackageCheck },
    ];
    function clear(href: string) {
        if (pending.current === href) {
            pending.current = null;
            setLoading(null);
        }
    }
    return (
        <nav
            aria-label="Driver navigation"
            className="fixed inset-x-0 bottom-0 z-30 border-t border-white/10 bg-[#0f2340] px-3 pt-2 pb-[max(0.5rem,env(safe-area-inset-bottom))] text-white"
        >
            {failure && (
                <p
                    role="alert"
                    className="px-2 pb-1 text-center text-xs text-white"
                >
                    {failure}
                </p>
            )}
            <div className="mx-auto grid w-full max-w-3xl grid-cols-3 gap-2">
                {tabs.map((tab) => {
                    const href = driverNavigationHref(tab.path, url, stored);
                    const active =
                        path === tab.path ||
                        (tab.title === 'Routes' &&
                            path.startsWith('/driver/routes/'));
                    return (
                        <Link
                            key={tab.title}
                            href={href}
                            async={false}
                            aria-current={active ? 'page' : undefined}
                            aria-busy={loading === href}
                            onBefore={() =>
                                pending.current === href ? false : undefined
                            }
                            onStart={() => {
                                pending.current = href;
                                setLoading(href);
                                setFailure('');
                            }}
                            onFinish={() => clear(href)}
                            onCancel={() => clear(href)}
                            onError={() => {
                                clear(href);
                                setFailure(
                                    'Unable to navigate. Please try again.',
                                );
                            }}
                            onNetworkError={() => {
                                clear(href);
                                setFailure(
                                    'Connection lost. Tap the tab to retry.',
                                );
                            }}
                            className={cn(
                                'flex min-h-14 min-w-0 flex-col items-center justify-center gap-1 rounded-xl px-2 text-xs font-medium focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white',
                                active
                                    ? 'bg-white/15 text-white'
                                    : 'text-white/70 hover:bg-white/10',
                            )}
                        >
                            {loading === href ? (
                                <LoaderCircle
                                    className="size-5 animate-spin motion-reduce:animate-none"
                                    aria-hidden="true"
                                />
                            ) : (
                                <tab.icon
                                    className="size-5"
                                    aria-hidden="true"
                                />
                            )}
                            {tab.title}
                        </Link>
                    );
                })}
            </div>
        </nav>
    );
}
