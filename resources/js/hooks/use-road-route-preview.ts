import { useEffect, useState } from 'react';
import { preview } from '@/actions/App/Http/Controllers/Supervisor/RouteAssignmentController';

type RoadPreview = {
    geometry: { type: 'LineString'; coordinates: [number, number][] };
    distance_km: number;
    duration_seconds: number;
};
type Result = {
    key: string;
    data?: RoadPreview;
    error?: string;
    retryAt?: number;
};

export function useRoadRoutePreview(
    selected: string[],
    assignmentId?: string,
    editingAssignmentId?: string,
) {
    const key = JSON.stringify({
        worker_ids: selected,
        assignment_id: assignmentId ?? null,
        ...(editingAssignmentId
            ? { editing_assignment_id: editingAssignmentId }
            : {}),
    });
    const [result, setResult] = useState<Result | null>(null);
    const [attempt, setAttempt] = useState(0);
    useEffect(() => {
        const payload: { worker_ids: string[]; assignment_id: string | null } =
            JSON.parse(key);
        if (!payload.worker_ids.length) return;
        const controller = new AbortController();
        let cooldown: ReturnType<typeof setTimeout> | undefined;
        const timer = setTimeout(async () => {
            try {
                const csrf = document.cookie
                    .split(';')
                    .map((cookie) => cookie.trim())
                    .find((cookie) => cookie.startsWith('XSRF-TOKEN='));
                const headers = new Headers({
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                });
                if (csrf)
                    headers.set(
                        'X-XSRF-TOKEN',
                        decodeURIComponent(csrf.slice('XSRF-TOKEN='.length)),
                    );
                const response = await fetch(preview.url(), {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers,
                    body: key,
                    signal: controller.signal,
                });
                const body: RoadPreview & {
                    message?: string;
                    errors?: Record<string, string[]>;
                } = await response.json();
                if (controller.signal.aborted) return;
                if (!response.ok) {
                    const seconds =
                        response.status === 429
                            ? Math.min(
                                  3600,
                                  Math.max(
                                      1,
                                      Number(
                                          response.headers.get('Retry-After'),
                                      ) || 60,
                                  ),
                              )
                            : 0;
                    const failure: Result = {
                        key,
                        error:
                            body.errors?.worker_ids?.[0] ??
                            body.message ??
                            'Road preview could not be calculated. Please retry.',
                        retryAt: seconds
                            ? Date.now() + seconds * 1000
                            : undefined,
                    };
                    setResult(failure);
                    if (seconds)
                        cooldown = setTimeout(() => {
                            if (!controller.signal.aborted)
                                setResult({ ...failure, retryAt: undefined });
                        }, seconds * 1000);
                    return;
                }
                if (
                    !body.geometry ||
                    body.geometry.type !== 'LineString' ||
                    body.geometry.coordinates.length < 2 ||
                    !Number.isFinite(body.distance_km) ||
                    !Number.isFinite(body.duration_seconds)
                )
                    throw new Error('Invalid road preview');
                setResult({ key, data: body });
            } catch {
                if (!controller.signal.aborted)
                    setResult({
                        key,
                        error: 'Road preview could not be loaded. Check your connection and retry.',
                    });
            }
        }, 650);
        return () => {
            clearTimeout(timer);
            clearTimeout(cooldown);
            controller.abort();
        };
    }, [key, attempt]);
    const current = result?.key === key ? result : null;
    return {
        data: selected.length ? current?.data : undefined,
        error: selected.length ? current?.error : undefined,
        loading: selected.length > 0 && !current,
        retryAt: current?.retryAt,
        retry: () => {
            setResult(null);
            setAttempt((value) => value + 1);
        },
    };
}
