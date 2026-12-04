import { Link, usePage } from '@inertiajs/react';
import { LogOut, PanelLeftOpen } from 'lucide-react';
import type { ReactElement } from 'react';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { useInitials } from '@/hooks/use-initials';
import { cn } from '@/lib/utils';
import { logout } from '@/routes';
import type { ApplicationNavigationGroup } from '@/types/application-navigation';

function RailTooltip({
    label,
    children,
}: {
    label: string;
    children: ReactElement;
}) {
    return (
        <Tooltip delayDuration={200}>
            <TooltipTrigger asChild>{children}</TooltipTrigger>
            <TooltipContent
                hideArrow
                side="right"
                sideOffset={12}
                className="animate-none rounded-lg bg-brand-blue-light px-3 py-2 text-sm font-medium text-brand-blue shadow-sm data-[state=closed]:animate-none"
            >
                {label}
            </TooltipContent>
        </Tooltip>
    );
}

export default function ApplicationRail({
    navigation,
    onExpand,
}: {
    navigation: ApplicationNavigationGroup[];
    onExpand: () => void;
}) {
    const {
        url,
        props: { auth },
    } = usePage();
    const initials = useInitials();
    const path = url.split('?')[0];
    const iconClass =
        'flex size-11 items-center justify-center rounded-lg text-white/80 hover:bg-white/10 hover:text-white focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white';
    return (
        <div className="flex h-full flex-col items-center bg-[#0f2340] text-white">
            <div className="flex h-20 shrink-0 items-center">
                <RailTooltip label="Expand sidebar">
                    <button
                        type="button"
                        onClick={onExpand}
                        aria-label="Expand sidebar"
                        aria-expanded={false}
                        aria-controls="application-sidebar"
                        className={iconClass}
                    >
                        <PanelLeftOpen aria-hidden="true" className="size-5" />
                    </button>
                </RailTooltip>
            </div>
            <nav
                aria-label="Application navigation"
                className={cn(
                    'flex flex-1 flex-col gap-3 pb-3',
                    navigation.length > 4 &&
                        'application-nav-scroll min-h-0 overflow-y-auto',
                )}
            >
                {navigation.map((group) => (
                    <div
                        key={group.label}
                        role="group"
                        aria-label={group.label}
                        className="space-y-0.5"
                    >
                        {group.items.map((item) => (
                            <RailTooltip
                                key={item.title}
                                label={
                                    item.href
                                        ? item.title
                                        : `${item.title} ? Coming soon`
                                }
                            >
                                {item.href ? (
                                    <Link
                                        href={item.href}
                                        aria-label={item.title}
                                        aria-current={
                                            path === item.href
                                                ? 'page'
                                                : undefined
                                        }
                                        className={cn(
                                            iconClass,
                                            path === item.href &&
                                                'bg-white/15 text-white',
                                        )}
                                    >
                                        <item.icon
                                            aria-hidden="true"
                                            className="size-[18px]"
                                        />
                                    </Link>
                                ) : (
                                    <button
                                        type="button"
                                        aria-disabled="true"
                                        aria-label={`${item.title} ? Coming soon`}
                                        className={cn(
                                            iconClass,
                                            'cursor-default text-white/45 hover:bg-transparent hover:text-white/45',
                                        )}
                                    >
                                        <item.icon
                                            aria-hidden="true"
                                            className="size-[18px]"
                                        />
                                    </button>
                                )}
                            </RailTooltip>
                        ))}
                        {group.label === 'Account' && (
                            <RailTooltip label="Logout">
                                <Link
                                    href={logout()}
                                    as="button"
                                    aria-label="Logout"
                                    className={cn(
                                        iconClass,
                                        'bg-brand-red-light text-brand-red hover:bg-brand-red-light/90 hover:text-brand-red',
                                    )}
                                >
                                    <LogOut
                                        aria-hidden="true"
                                        className="size-[18px]"
                                    />
                                </Link>
                            </RailTooltip>
                        )}
                    </div>
                ))}
            </nav>
            <div className="flex w-full shrink-0 justify-center border-t border-white/10 py-4">
                <RailTooltip label={`${auth.user.name} ? ${auth.user.email}`}>
                    <span
                        tabIndex={0}
                        aria-label={`${auth.user.name}, ${auth.user.email}`}
                        className="rounded-full focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white"
                    >
                        <Avatar className="size-10">
                            <AvatarImage
                                src={auth.user.profile_pic ?? undefined}
                                alt=""
                                className="object-cover"
                            />
                            <AvatarFallback className="bg-brand-blue-hover text-sm font-semibold text-white">
                                {initials(auth.user.name)}
                            </AvatarFallback>
                        </Avatar>
                    </span>
                </RailTooltip>
            </div>
        </div>
    );
}
