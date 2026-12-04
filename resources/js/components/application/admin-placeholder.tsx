import { Head } from '@inertiajs/react';
import { CircleDashed } from 'lucide-react';
export default function AdminPlaceholder({
    title,
    description,
}: {
    title: string;
    description: string;
}) {
    return (
        <>
            <Head title={title} />
            <header className="mb-8 space-y-2">
                <h1 className="text-2xl font-semibold tracking-tight md:text-3xl">
                    {title}
                </h1>
                <p className="max-w-2xl text-sm leading-relaxed text-muted-foreground">
                    {description}
                </p>
            </header>
            <section className="flex min-h-64 flex-col items-center justify-center rounded-xl border border-border bg-background px-6 py-12 text-center">
                <div className="mb-4 flex size-12 items-center justify-center rounded-lg bg-muted text-muted-foreground">
                    <CircleDashed aria-hidden="true" className="size-6" />
                </div>
                <h2 className="text-base font-semibold">Workspace prepared</h2>
                <p className="mt-2 max-w-sm text-sm leading-relaxed text-muted-foreground">
                    This section is ready for development. No operational data
                    is available yet.
                </p>
            </section>
        </>
    );
}
