import { PanelLeft } from 'lucide-react';

type Props = {
    title: string;
    desktopExpanded: boolean;
    mobileExpanded: boolean;
    onToggle: () => void;
};
export default function ApplicationHeader({
    title,
    desktopExpanded,
    mobileExpanded,
    onToggle,
}: Props) {
    return (
        <header className="sticky top-0 z-20 flex min-h-18 shrink-0 items-center gap-3 border-b border-border bg-background px-4 md:px-8">
            {[
                { mobile: true, expanded: mobileExpanded },
                { mobile: false, expanded: desktopExpanded },
            ].map(({ mobile, expanded }) => (
                <button
                    key={String(mobile)}
                    type="button"
                    onClick={onToggle}
                    aria-label="Toggle navigation"
                    aria-expanded={expanded}
                    aria-controls={
                        mobile
                            ? 'application-mobile-sidebar'
                            : 'application-sidebar'
                    }
                    className={`${mobile ? 'flex lg:hidden' : 'hidden lg:flex'} size-11 shrink-0 items-center justify-center rounded-lg text-muted-foreground hover:bg-accent hover:text-foreground focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring`}
                >
                    <PanelLeft aria-hidden="true" className="size-5" />
                </button>
            ))}
            <div className="min-w-0">
                <p className="text-xs text-muted-foreground">Administration</p>
                <p className="truncate text-sm font-semibold text-foreground">
                    {title}
                </p>
            </div>
        </header>
    );
}
