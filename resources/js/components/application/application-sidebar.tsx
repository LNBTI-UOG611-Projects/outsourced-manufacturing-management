import { Link, usePage } from '@inertiajs/react';
import { LogOut, PanelLeftClose } from 'lucide-react';
import whiteLogo from '@/assets/brand/white_logo.svg';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { useInitials } from '@/hooks/use-initials';
import { cn } from '@/lib/utils';
import { logout } from '@/routes';
import type { ApplicationNavigationGroup } from '@/types/application-navigation';

type Props = {
    navigation: ApplicationNavigationGroup[];
    onNavigate?: () => void;
    onToggle?: () => void;
};
const itemClass =
    'flex min-h-10 w-full items-center gap-3 rounded-lg px-3 py-2 text-sm font-medium text-white/80 transition-colors hover:bg-white/10 hover:text-white focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white';
export default function ApplicationSidebar({
    navigation,
    onNavigate,
    onToggle,
}: Props) {
    const {
        url,
        props: { auth },
    } = usePage();
    const initials = useInitials();
    const path = url.split('?')[0];
    return (
        <div className="flex h-full min-h-0 flex-col bg-[#0f2340] text-white">
            <div className="flex h-20 shrink-0 items-center gap-2 px-4">
                <img
                    src={whiteLogo}
                    alt="IOMDMS"
                    width={1588}
                    height={301}
                    className="h-auto w-0 min-w-0 flex-1 object-contain"
                />
                {onToggle && (
                    <button
                        type="button"
                        onClick={onToggle}
                        aria-label="Collapse sidebar"
                        aria-expanded={true}
                        aria-controls="application-sidebar"
                        className="hidden size-11 shrink-0 items-center justify-center rounded-lg text-white/80 hover:bg-white/10 hover:text-white focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white xl:flex"
                    >
                        <PanelLeftClose aria-hidden="true" className="size-5" />
                    </button>
                )}
            </div>
            <nav
                aria-label="Application navigation"
                className={cn(
                    'flex-1 space-y-3 px-4 pb-3',
                    navigation.length > 4 &&
                        'application-nav-scroll min-h-0 overflow-y-auto',
                )}
            >
                {navigation.map((group) => (
                    <div key={group.label}>
                        <h2 className="mb-1 px-3 text-[11px] font-semibold tracking-[0.12em] text-white/55 uppercase">
                            {group.label}
                        </h2>
                        <ul className="space-y-0.5">
                            {group.items.map((item) => {
                                if (!item.href) {
                                    return (
                                        <li key={item.title}>
                                            <button
                                                type="button"
                                                aria-disabled="true"
                                                title="Coming soon"
                                                className={cn(
                                                    itemClass,
                                                    'cursor-default text-white/45 hover:bg-transparent hover:text-white/45',
                                                )}
                                            >
                                                <item.icon
                                                    aria-hidden="true"
                                                    className="size-[18px] shrink-0"
                                                />
                                                <span className="min-w-0 break-words">
                                                    {item.title}
                                                    <span className="sr-only">
                                                        {' '}
                                                        ? Coming soon
                                                    </span>
                                                </span>
                                            </button>
                                        </li>
                                    );
                                }
                                const active = path === item.href;
                                return (
                                    <li key={item.href}>
                                        <Link
                                            href={item.href}
                                            onClick={onNavigate}
                                            aria-current={
                                                active ? 'page' : undefined
                                            }
                                            className={cn(
                                                itemClass,
                                                active &&
                                                    'bg-white/15 text-white',
                                            )}
                                        >
                                            <item.icon
                                                aria-hidden="true"
                                                className="size-[18px] shrink-0"
                                            />
                                            <span className="min-w-0 break-words">
                                                {item.title}
                                            </span>
                                        </Link>
                                    </li>
                                );
                            })}
                            {group.label === 'Account' && (
                                <li>
                                    <Link
                                        href={logout()}
                                        as="button"
                                        onClick={onNavigate}
                                        className={cn(
                                            itemClass,
                                            'bg-brand-red-light text-brand-red hover:bg-brand-red-light/90 hover:text-brand-red',
                                        )}
                                    >
                                        <LogOut
                                            aria-hidden="true"
                                            className="size-[18px] shrink-0"
                                        />
                                        Logout
                                    </Link>
                                </li>
                            )}
                        </ul>
                    </div>
                ))}
            </nav>
            <div className="mt-auto flex shrink-0 items-center gap-3 border-t border-white/10 px-5 py-4">
                <Avatar className="size-10">
                    <AvatarImage
                        src={auth.user.profile_pic ?? undefined}
                        alt={auth.user.name}
                        className="object-cover"
                    />
                    <AvatarFallback className="bg-brand-blue-hover text-sm font-semibold text-white">
                        {initials(auth.user.name)}
                    </AvatarFallback>
                </Avatar>
                <div className="min-w-0 flex-1">
                    <p
                        className="truncate text-sm font-medium text-white"
                        title={auth.user.name}
                    >
                        {auth.user.name}
                    </p>
                    <p
                        className="mt-0.5 truncate text-xs text-white/65"
                        title={auth.user.email}
                    >
                        {auth.user.email}
                    </p>
                </div>
            </div>
        </div>
    );
}
