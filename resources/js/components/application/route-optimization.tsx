import { useEffect, useRef, useState } from 'react';
import { Sparkles } from 'lucide-react';
import { optimize } from '@/actions/App/Http/Controllers/Supervisor/RouteAssignmentController';
import { Button } from '@/components/ui/button';
import type { RouteWorker } from '@/types/route-planning';

type ComparisonRoute = {
    worker_ids: string[];
    distance_km: number;
    duration_seconds: number;
};
type Suggestion = {
    manual: ComparisonRoute;
    optimized: ComparisonRoute;
    improved: boolean;
    method: string;
    note: string;
};

export default function RouteOptimization({
    selected,
    workers,
    disabled,
    onApply,
    editingAssignmentId,
}: {
    selected: string[];
    workers: RouteWorker[];
    disabled: boolean;
    onApply: (ids: string[]) => void;
    editingAssignmentId?: string;
}) {
    const key = JSON.stringify(selected);
    const request = useRef<AbortController | null>(null);
    const [pendingKey, setPendingKey] = useState<string | null>(null);
    const [suggestion, setSuggestion] = useState<{
        key: string;
        data: Suggestion;
    } | null>(null);
    const [failure, setFailure] = useState<{
        key: string;
        text: string;
    } | null>(null);
    const [retryAt, setRetryAt] = useState(0);
    const [clock, setClock] = useState(0);
    useEffect(() => () => request.current?.abort(), [key]);
    useEffect(() => {
        if (!retryAt) return;
        const timer = setTimeout(
            () => setClock(Date.now()),
            Math.max(0, retryAt - Date.now()),
        );
        return () => clearTimeout(timer);
    }, [retryAt]);
    const pending = pendingKey === key;
    const current = suggestion?.key === key ? suggestion.data : null;
    const coolingDown = retryAt > Math.max(clock, Date.now());
    const names = new Map(
        workers.map((worker) => [worker.user_id, worker.name]),
    );

    async function calculate() {
        if (
            pending ||
            disabled ||
            coolingDown ||
            selected.length < 2 ||
            selected.length > 20
        )
            return;
        const controller = new AbortController();
        request.current?.abort();
        request.current = controller;
        setPendingKey(key);
        setSuggestion(null);
        setFailure(null);
        const ids = [...selected];
        try {
            const token = document.cookie
                .split(';')
                .map((cookie) => cookie.trim())
                .find((cookie) => cookie.startsWith('XSRF-TOKEN='));
            const headers = new Headers({
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            });
            if (token)
                headers.set(
                    'X-XSRF-TOKEN',
                    decodeURIComponent(token.slice('XSRF-TOKEN='.length)),
                );
            const response = await fetch(optimize.url(), {
                method: 'POST',
                credentials: 'same-origin',
                headers,
                body: JSON.stringify({
                    worker_ids: ids,
                    ...(editingAssignmentId
                        ? { editing_assignment_id: editingAssignmentId }
                        : {}),
                }),
                signal: controller.signal,
            });
            const data: Suggestion & {
                message?: string;
                errors?: Record<string, string[]>;
            } = await response.json();
            if (controller.signal.aborted) return;
            if (!response.ok) {
                if (response.status === 429)
                    setRetryAt(
                        Date.now() +
                            Math.min(
                                3600,
                                Math.max(
                                    1,
                                    Number(
                                        response.headers.get('Retry-After'),
                                    ) || 60,
                                ),
                            ) *
                                1000,
                    );
                setFailure({
                    key,
                    text:
                        data.errors?.worker_ids?.[0] ??
                        data.message ??
                        'Optimization is unavailable. Your manual route is unchanged.',
                });
                return;
            }
            const suggested = data.optimized?.worker_ids;
            if (
                !Array.isArray(suggested) ||
                suggested.length !== ids.length ||
                new Set(suggested).size !== ids.length ||
                suggested.some((id) => !ids.includes(id)) ||
                JSON.stringify(data.manual?.worker_ids) !== key ||
                !Number.isFinite(data.manual.distance_km) ||
                !Number.isFinite(data.optimized.distance_km) ||
                !Number.isFinite(data.manual.duration_seconds) ||
                !Number.isFinite(data.optimized.duration_seconds)
            ) {
                throw new Error('Invalid optimization response');
            }
            setSuggestion({ key, data });
        } catch {
            if (!controller.signal.aborted)
                setFailure({
                    key,
                    text: 'Optimization could not be loaded. Your manual route is unchanged.',
                });
        } finally {
            if (request.current === controller) setPendingKey(null);
        }
    }

    return (
        <div className="space-y-3 border-t border-ash-100 pt-4">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <Button
                    type="button"
                    variant="outline"
                    disabled={
                        disabled ||
                        pending ||
                        coolingDown ||
                        selected.length < 2 ||
                        selected.length > 20
                    }
                    onClick={() => void calculate()}
                >
                    <Sparkles className="size-4" />
                    {pending
                        ? 'Optimizing…'
                        : coolingDown
                          ? 'Retry after cooldown'
                          : 'Optimize Route'}
                </Button>
                <span className="text-xs text-ash-500">
                    Optional · 2–20 stops
                </span>
            </div>
            {pending && (
                <p role="status" className="text-sm text-ash-600">
                    Comparing road-distance stop orders. Your route has not
                    changed.
                </p>
            )}
            {failure?.key === key && (
                <p role="alert" className="text-sm text-brand-red">
                    {failure.text}
                </p>
            )}
            {current && (
                <section
                    aria-label="Manual versus optimized route comparison"
                    className="space-y-4 rounded-xl border border-ash-200 bg-ash-50 p-4"
                >
                    <div className="grid grid-cols-2 gap-4">
                        {(
                            [
                                ['Manual', current.manual],
                                ['Optimized', current.optimized],
                            ] as const
                        ).map(([label, route]) => (
                            <div key={label} className="min-w-0 space-y-2">
                                <h4 className="text-sm font-semibold text-brand-blue">
                                    {label}
                                </h4>
                                <p className="text-sm font-medium">
                                    {route.distance_km.toFixed(2)} km
                                </p>
                                <p className="text-xs text-ash-600">
                                    {Math.max(
                                        1,
                                        Math.round(route.duration_seconds / 60),
                                    )}{' '}
                                    min driving
                                </p>
                                <p className="text-xs text-ash-500">
                                    Start: Warehouse
                                </p>
                                <ol className="list-inside list-decimal space-y-1 text-xs text-ash-700">
                                    {route.worker_ids.map((id) => (
                                        <li
                                            key={id}
                                            className="wrap-break-word"
                                        >
                                            {names.get(id) ?? 'Worker'}
                                        </li>
                                    ))}
                                </ol>
                            </div>
                        ))}
                    </div>
                    <p className="text-sm font-medium text-brand-blue">
                        {current.improved
                            ? `${Math.max(0, current.manual.distance_km - current.optimized.distance_km).toFixed(2)} km shorter in the road preview`
                            : 'No shorter road route found; the manual order is retained.'}
                    </p>
                    <p className="text-xs leading-relaxed text-ash-600">
                        {current.method}. {current.note}
                    </p>
                    <div className="flex flex-wrap justify-end gap-2">
                        <Button
                            type="button"
                            variant="outline"
                            disabled={disabled}
                            onClick={() => {
                                setSuggestion(null);
                                setFailure(null);
                            }}
                        >
                            Keep Manual Route
                        </Button>
                        <Button
                            type="button"
                            disabled={disabled || !current.improved}
                            onClick={() => {
                                onApply([...current.optimized.worker_ids]);
                                setSuggestion(null);
                                setFailure(null);
                            }}
                        >
                            Use Optimized Route
                        </Button>
                    </div>
                </section>
            )}
        </div>
    );
}
