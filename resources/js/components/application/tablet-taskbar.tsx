import { Link, usePage } from '@inertiajs/react';
import { LogOut } from 'lucide-react';
import {
    DropdownMenu,
    DropdownMenuTrigger,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
} from '@/components/ui/dropdown-menu';
import { cn } from '@/lib/utils';
import { logout } from '@/routes';
import type { ApplicationNavigationGroup } from '@/types/application-navigation';

export default function TabletTaskbar({
    navigation,
}: {
    navigation: ApplicationNavigationGroup[];
}) {
    const { url } = usePage();
    const path = url.split('?')[0];
    const triggerClass =
        'group flex h-12 min-w-12 items-center justify-center gap-0 rounded-lg px-3 text-white/85 hover:bg-white/10 hover:text-white focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white data-[state=open]:bg-white/15';
    return (
        <nav
            aria-label="Workspace taskbar"
            className="fixed inset-x-0 bottom-0 z-40 flex justify-center border-t border-white/10 bg-[#0f2340] px-4 pt-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] text-white shadow-[0_-4px_16px_rgb(16_35_64/0.08)]"
        >
            <ul className="flex max-w-full items-center justify-center gap-2">
                {navigation.map((group) => {
                    const Icon = group.items[0].icon;
                    const active = group.items.some(
                        (item) => item.href === path,
                    );
                    return (
                        <li key={group.label}>
                            <DropdownMenu>
                                <DropdownMenuTrigger asChild>
                                    <button
                                        type="button"
                                        aria-label={group.label}
                                        className={cn(
                                            triggerClass,
                                            active && 'bg-white/15 text-white',
                                        )}
                                    >
                                        <Icon
                                            aria-hidden="true"
                                            className="size-5 shrink-0"
                                        />
                                        <span className="max-w-0 overflow-hidden text-sm whitespace-nowrap opacity-0 transition-[max-width,opacity,margin] duration-150 group-hover:ml-2 group-hover:max-w-48 group-hover:opacity-100 group-focus-visible:ml-2 group-focus-visible:max-w-48 group-focus-visible:opacity-100 group-data-[state=open]:ml-2 group-data-[state=open]:max-w-48 group-data-[state=open]:opacity-100 motion-reduce:transition-none">
                                            {group.label}
                                        </span>
                                    </button>
                                </DropdownMenuTrigger>
                                <DropdownMenuContent
                                    side="top"
                                    align="center"
                                    sideOffset={16}
                                    collisionPadding={16}
                                    className="max-h-[var(--radix-dropdown-menu-content-available-height)] w-64 overflow-y-auto rounded-xl border-ash-200 bg-ash-50 p-2 text-soft-black shadow-lg"
                                >
                                    <DropdownMenuLabel className="px-3 py-2 text-xs text-ash-500">
                                        {group.label}
                                    </DropdownMenuLabel>
                                    {group.items.map((item) =>
                                        item.href ? (
                                            <DropdownMenuItem
                                                key={item.title}
                                                asChild
                                                className="min-h-11 rounded-lg px-3 focus:bg-brand-blue-light focus:text-brand-blue"
                                            >
                                                <Link
                                                    href={item.href}
                                                    aria-current={
                                                        item.href === path
                                                            ? 'page'
                                                            : undefined
                                                    }
                                                    className={cn(
                                                        item.href === path &&
                                                            'bg-brand-blue-light text-brand-blue',
                                                    )}
                                                >
                                                    <item.icon
                                                        aria-hidden="true"
                                                        className="mr-2 size-4 shrink-0"
                                                    />
                                                    {item.title}
                                                </Link>
                                            </DropdownMenuItem>
                                        ) : (
                                            <DropdownMenuItem
                                                key={item.title}
                                                disabled
                                                className="min-h-11 rounded-lg px-3"
                                            >
                                                <item.icon
                                                    aria-hidden="true"
                                                    className="mr-2 size-4 shrink-0"
                                                />
                                                <span>{item.title}</span>
                                                <span className="ml-auto pl-2 text-[10px]">
                                                    Soon
                                                </span>
                                            </DropdownMenuItem>
                                        ),
                                    )}
                                    {group.label === 'Account' && (
                                        <>
                                            <DropdownMenuSeparator className="bg-ash-200" />
                                            <DropdownMenuItem
                                                asChild
                                                className="min-h-11 rounded-lg px-3 text-brand-red focus:bg-brand-red-light focus:text-brand-red"
                                            >
                                                <Link
                                                    href={logout()}
                                                    as="button"
                                                    className="w-full"
                                                >
                                                    <LogOut
                                                        aria-hidden="true"
                                                        className="mr-2 size-4"
                                                    />
                                                    Logout
                                                </Link>
                                            </DropdownMenuItem>
                                        </>
                                    )}
                                </DropdownMenuContent>
                            </DropdownMenu>
                        </li>
                    );
                })}
            </ul>
        </nav>
    );
}
