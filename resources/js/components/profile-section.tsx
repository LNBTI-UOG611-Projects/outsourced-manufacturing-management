import type { ReactNode } from 'react';

export default function ProfileSection({
    title,
    id,
    actions,
    children,
}: {
    title: string;
    id: string;
    actions?: ReactNode;
    children: ReactNode;
}) {
    return (
        <section
            id={id}
            aria-labelledby={`${id}-heading`}
            className="min-w-0 scroll-mt-28 space-y-4 border-t border-ash-200 pt-5"
        >
            <div className="flex flex-wrap items-center justify-between gap-3">
                <h2
                    id={`${id}-heading`}
                    className="text-base font-semibold text-brand-blue"
                >
                    {title}
                </h2>
                {actions}
            </div>
            {children}
        </section>
    );
}
