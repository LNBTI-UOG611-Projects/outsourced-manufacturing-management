import type { RoutePreview } from '@/types/route-planning';

export function RoutePreviewProgress({ preview }: { preview: RoutePreview }) {
    const current = preview.workers.find(
        (worker) =>
            worker.visit_status === null ||
            worker.visit_status === undefined ||
            worker.visit_status === 'pending' ||
            worker.visit_status === 'arrived',
    );
    const progress = preview.assignment.journey_progress ?? {
        completed: preview.workers.filter(
            (worker) => worker.visit_status === 'completed',
        ).length,
        total: preview.workers.length,
        current_number: current?.stop_sequence ?? null,
        current_worker: current?.name ?? null,
    };
    return (
        <JourneyProgress
            status={preview.assignment.status}
            progress={progress}
        />
    );
}

export default function JourneyProgress({
    status,
    progress,
    showRing = true,
}: {
    status: string;
    showRing?: boolean;
    progress: {
        completed: number;
        total: number;
        current_number: number | null;
        current_worker: string | null;
    };
}) {
    return (
        <div className="mt-3 flex items-center gap-3 rounded-xl bg-ash-50 p-3">
            {showRing && (
                <JourneyProgressRing
                    completed={progress.completed}
                    total={progress.total}
                />
            )}
            <div className="min-w-0 text-xs">
                <p className="font-semibold text-brand-blue">
                    Journey:{' '}
                    {status === 'in_progress'
                        ? 'In Progress'
                        : status === 'completed'
                          ? 'Completed'
                          : status === 'cancelled'
                            ? 'Cancelled'
                            : 'Scheduled'}
                </p>
                <p className="mt-1 text-ash-600">
                    {progress.completed} / {progress.total} stops completed
                </p>
                {progress.current_number !== null &&
                    status === 'in_progress' && (
                        <p className="mt-1 truncate text-brand-blue">
                            Stop {progress.current_number}:{' '}
                            {progress.current_worker}
                        </p>
                    )}
            </div>
        </div>
    );
}

export function JourneyProgressRing({
    completed,
    total,
    className = 'size-14',
}: {
    completed: number;
    total: number;
    className?: string;
}) {
    const percent =
        total > 0 ? Math.min(100, Math.round((completed / total) * 100)) : 0;
    return (
        <div
            className={`relative shrink-0 ${className}`}
            role="progressbar"
            aria-label="Completed journey stops"
            aria-valuemin={0}
            aria-valuemax={100}
            aria-valuenow={percent}
        >
            <svg
                viewBox="0 0 40 40"
                className="size-full -rotate-90"
                aria-hidden="true"
            >
                <circle
                    cx="20"
                    cy="20"
                    r="17"
                    fill="none"
                    stroke="#e5e7eb"
                    strokeWidth="3"
                />
                <circle
                    cx="20"
                    cy="20"
                    r="17"
                    fill="none"
                    stroke={percent === 100 ? '#15803d' : '#102340'}
                    strokeWidth="3"
                    strokeLinecap="round"
                    strokeDasharray={106.81}
                    strokeDashoffset={106.81 * (1 - percent / 100)}
                    className="transition-[stroke-dashoffset] duration-700 motion-reduce:transition-none"
                />
            </svg>
            <span className="absolute inset-0 flex items-center justify-center text-xs font-semibold text-brand-blue">
                {percent}%
            </span>
        </div>
    );
}
