import { Head, Link } from '@inertiajs/react';
import { ArrowRight, CalendarDays } from 'lucide-react';
import { index as weeklyRoutes } from '@/routes/supervisor/route-assignment';

export default function Dashboard() {
    return (
        <>
            <Head title="Supervisor dashboard" />
            <Link
                href={weeklyRoutes.url()}
                className="supervisor-planning-cta flex min-h-11 w-full items-center gap-3 rounded-md bg-green-700 px-4 py-2.5 text-sm font-semibold text-white shadow-sm transition-colors hover:bg-green-800 focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-green-700"
            >
                <CalendarDays aria-hidden="true" className="size-5 shrink-0" />
                <span className="flex-1">Plan Next Week</span>
                <ArrowRight aria-hidden="true" className="size-4 shrink-0" />
            </Link>
        </>
    );
}
