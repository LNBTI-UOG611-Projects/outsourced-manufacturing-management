import { Link, usePage } from '@inertiajs/react';
import { LogOut } from 'lucide-react';
import { useState } from 'react';
import { cn } from '@/lib/utils';
import { logout } from '@/routes';
import type { ApplicationNavigationGroup } from '@/types/application-navigation';

export default function TabletTaskbar({
    navigation,
}: {
    navigation: ApplicationNavigationGroup[];
}) {
    const { url } = usePage();
    const [hint, setHint] = useState<string | null>(null);
    const path = url.split('?')[0];
    const items = navigation.flatMap((group) => group.items);
    const itemClass =
        'group flex h-11 min-w-11 shrink-0 items-center justify-center rounded-lg px-3 text-white/85 transition-colors duration-150 hover:bg-white/10 hover:text-white focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white motion-reduce:transition-none';
    const labelClass =
        'max-w-0 overflow-hidden text-sm whitespace-nowrap opacity-0 transition-[max-width,opacity,margin] duration-150 group-hover:ml-2 group-hover:max-w-32 group-hover:opacity-100 group-focus-visible:ml-2 group-focus-visible:max-w-32 group-focus-visible:opacity-100 motion-reduce:transition-none';

    return (
        <nav
            aria-label="Workspace taskbar"
            className="fixed inset-x-0 bottom-0 z-40 flex items-end gap-2 border-t border-white/10 bg-[#0f2340] px-2 pt-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] text-white shadow-[0_-4px_16px_rgb(16_35_64/0.08)]"
        >
            <ul
                className={cn(
                    'flex min-w-0 flex-1 flex-wrap content-center items-center justify-center gap-0.5',
                    items.length > 11 && 'min-h-[5.75rem] lg:min-h-11',
                )}
            >
                {items.map((item) => {
                    const active = item.href === path;
                    const expanded = active || hint === item.title;
                    const Icon = item.icon;
                    const content = (
                        <>
                            <Icon
                                aria-hidden="true"
                                className="size-5 shrink-0"
                            />
                            <span
                                className={cn(
                                    labelClass,
                                    expanded && 'ml-2 max-w-32 opacity-100',
                                )}
                            >
                                {item.title}
                            </span>
                        </>
                    );
                    return (
                        <li key={item.title} className="shrink-0">
                            {item.href ? (
                                <Link
                                    href={item.href}
                                    aria-label={item.title}
                                    aria-current={active ? 'page' : undefined}
                                    className={cn(
                                        itemClass,
                                        active && 'bg-white/15 text-white',
                                    )}
                                    onClick={() => setHint(null)}
                                >
                                    {content}
                                </Link>
                            ) : (
                                <button
                                    type="button"
                                    aria-label={item.title + ' - Coming soon'}
                                    aria-disabled="true"
                                    className={cn(itemClass, 'text-white/45')}
                                    onClick={() =>
                                        setHint(
                                            hint === item.title
                                                ? null
                                                : item.title,
                                        )
                                    }
                                    onBlur={() => setHint(null)}
                                    onKeyDown={(event) => {
                                        if (event.key === 'Escape')
                                            setHint(null);
                                    }}
                                >
                                    {content}
                                </button>
                            )}
                        </li>
                    );
                })}
            </ul>
            <Link
                href={logout()}
                as="button"
                aria-label="Logout"
                className={cn(
                    itemClass,
                    'bg-brand-red-light text-brand-red hover:bg-brand-red-light/90 hover:text-brand-red',
                )}
            >
                <LogOut aria-hidden="true" className="size-5 shrink-0" />
                <span className={labelClass}>Logout</span>
            </Link>
        </nav>
    );
}
