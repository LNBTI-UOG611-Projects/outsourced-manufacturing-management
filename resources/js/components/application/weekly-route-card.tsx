import type { ReactNode } from 'react';
import { Expand, Pencil } from 'lucide-react';
import JourneyProgress, {
    JourneyProgressRing,
} from '@/components/application/journey-progress';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import type { RouteAssignment } from '@/types/route-planning';

export function canReviewProposedRoute(route: RouteAssignment): boolean {
    return (
        route.route_status === 'proposed' &&
        route.status === 'scheduled' &&
        Number(route.protected_count) === 0
    );
}

export function selectedProposedRoutes(
    routes: RouteAssignment[],
    ids: string[],
): RouteAssignment[] {
    return routes.filter(
        (route) =>
            ids.includes(route.assign_id) && canReviewProposedRoute(route),
    );
}

export default function WeeklyRouteCard({
    route,
    selected,
    onSelect,
    onEdit,
    onView,
    actions,
}: {
    route: RouteAssignment;
    selected: boolean;
    onSelect: (selected: boolean) => void;
    onEdit: () => void;
    onView: () => void;
    actions?: ReactNode;
}) {
    const editable = canReviewProposedRoute(route);
    const initials = route.driver_name
        .trim()
        .split(/\s+/)
        .slice(0, 2)
        .map((part) => part[0])
        .join('')
        .toUpperCase();
    return (
        <article
            className={`flex h-full min-w-0 flex-col gap-4 rounded-2xl border bg-white p-4 text-brand-blue sm:p-5 ${selected ? 'border-brand-blue ring-1 ring-brand-blue' : 'border-ash-200'}`}
        >
            <header className="flex flex-wrap items-start gap-3">
                {editable && (
                    <Checkbox
                        className="mt-1 size-5"
                        checked={selected}
                        onCheckedChange={(value) => onSelect(value === true)}
                        aria-label={`Select ${route.route_name}`}
                    />
                )}
                <div className="min-w-0 flex-1 basis-40">
                    <h2 className="text-lg font-semibold wrap-break-word">
                        {route.route_name}
                    </h2>
                    <p className="mt-1 text-sm text-ash-600">
                        {new Intl.DateTimeFormat('en-GB', {
                            weekday: 'short',
                            day: 'numeric',
                            month: 'short',
                            year: 'numeric',
                        }).format(
                            new Date(
                                `${route.schedule_date.slice(0, 10)}T12:00:00`,
                            ),
                        )}
                    </p>
                </div>
                <div className="flex flex-wrap gap-1.5 text-xs font-medium">
                    <span
                        className={`rounded-md px-2 py-1 ${route.optimization_status === 'optimized' ? 'bg-green-50 text-green-700' : 'bg-ash-100 text-ash-600'}`}
                    >
                        {route.optimization_status === 'optimized'
                            ? 'Optimized'
                            : 'Not Optimized'}
                    </span>
                    <span
                        className={`rounded-md px-2 py-1 capitalize ${route.route_status === 'approved' ? 'bg-green-50 text-green-700' : route.route_status === 'cancelled' ? 'bg-brand-red-light text-brand-red' : 'bg-brand-blue-light text-brand-blue'}`}
                    >
                        {route.route_status}
                    </span>
                </div>
            </header>
            <div className="flex items-center gap-3 rounded-xl bg-ash-50 p-3">
                <Avatar className="size-12 shrink-0">
                    <AvatarImage
                        src={route.driver_photo_url ?? undefined}
                        alt={route.driver_name}
                        className="object-cover"
                    />
                    <AvatarFallback className="bg-brand-blue text-sm font-semibold text-white">
                        {initials}
                    </AvatarFallback>
                </Avatar>
                <div className="min-w-0 flex-1">
                    <p className="font-semibold wrap-break-word">
                        {route.driver_name}
                    </p>
                    <p className="mt-1 text-xs text-ash-600">
                        {route.vehicle_number}
                    </p>
                </div>
                <p className="shrink-0 text-xs whitespace-nowrap text-ash-600 sm:text-sm">
                    <span className="font-semibold text-brand-blue">
                        {route.stop_count}
                    </span>{' '}
                    stops
                    {' · '}
                    <span className="font-semibold text-brand-blue">
                        {route.planned_dist_km === null
                            ? '—'
                            : Number(route.planned_dist_km).toFixed(2)}
                    </span>{' '}
                    km
                    {' · '}
                    <span className="font-semibold text-brand-blue">
                        {route.estimated_duration_min ?? '—'}
                    </span>{' '}
                    min
                </p>
            </div>
            <div className="grid flex-1 grid-cols-[minmax(0,1fr)_minmax(7rem,0.65fr)] items-center gap-3">
                <div className="min-w-0">
                    <ol aria-label="Worker stop sequence">
                        {route.stop_names.slice(0, 4).map((name, position) => (
                            <li
                                key={position}
                                className="relative flex min-h-10 items-start gap-2 pb-3 last:pb-0"
                            >
                                {position <
                                    Math.min(route.stop_names.length, 4) -
                                        1 && (
                                    <span
                                        aria-hidden="true"
                                        className="absolute top-7 bottom-0 left-3.5 w-px bg-ash-300"
                                    />
                                )}
                                <span className="relative flex size-7 shrink-0 items-center justify-center rounded-full border border-brand-blue bg-white text-xs font-semibold">
                                    {position + 1}
                                </span>
                                <span className="pt-1 text-sm font-medium wrap-break-word">
                                    {name}
                                </span>
                            </li>
                        ))}
                    </ol>
                    {route.stop_names.length > 4 && (
                        <button
                            type="button"
                            onClick={onView}
                            className="mt-3 text-left text-xs font-semibold text-brand-blue underline-offset-4 hover:underline focus-visible:outline-2"
                        >
                            +{route.stop_names.length - 4} more{' '}
                            {route.stop_names.length - 4 === 1
                                ? 'stop'
                                : 'stops'}
                        </button>
                    )}
                </div>
                <div className="flex min-w-0 flex-col items-center text-center">
                    <JourneyProgressRing
                        completed={route.journey_progress.completed}
                        total={route.journey_progress.total}
                        className="size-24 sm:size-28"
                    />
                    <JourneyProgress
                        status={route.status}
                        progress={route.journey_progress}
                        showRing={false}
                    />
                </div>
            </div>
            <footer className="mt-auto space-y-2 border-t border-ash-100 pt-3">
                {actions && (
                    <div className="flex flex-wrap gap-2">{actions}</div>
                )}
                <div
                    className={`grid gap-2 ${editable ? 'grid-cols-2' : 'grid-cols-1'}`}
                >
                    {editable && (
                        <Button className="w-full" onClick={onEdit}>
                            <Pencil className="size-4" />
                            Edit Route
                        </Button>
                    )}
                    <Button
                        variant="outline"
                        className="w-full"
                        onClick={onView}
                    >
                        See more
                        <Expand className="size-4" />
                    </Button>
                </div>
            </footer>
        </article>
    );
}
