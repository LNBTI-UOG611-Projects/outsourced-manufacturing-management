import type { DriverJourneyFilters } from '@/types/driver-journey';
export function driverSelectionKey(id: string) {
    return 'iomdms-driver-route:' + id;
}
export function safeDriverSelection(
    value: unknown,
): DriverJourneyFilters | null {
    if (!value || typeof value !== 'object') return null;
    const data = value as Record<string, unknown>;
    if (
        typeof data.assignment !== 'string' ||
        !/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i.test(
            data.assignment,
        )
    )
        return null;
    const week =
        typeof data.week === 'string' &&
        ['all', 'previous', 'current', 'upcoming'].includes(data.week)
            ? data.week
            : 'all';
    const week_start =
        week === 'previous' &&
        typeof data.week_start === 'string' &&
        /^\d{4}-\d{2}-\d{2}$/.test(data.week_start)
            ? data.week_start
            : '';
    return { assignment: data.assignment, week, week_start };
}
export function driverNavigationHref(
    base: string,
    current: string,
    stored: unknown,
): string {
    if (base === '/driver/dashboard') return base;
    const [path, raw] = current.split('?');
    const query = new URLSearchParams(raw ?? '');
    let selection: DriverJourneyFilters | null;
    if (query.has('assignment') || query.has('week'))
        selection = safeDriverSelection(Object.fromEntries(query));
    else {
        const id = path.match(
            /^\/driver\/routes\/([^/]+)\/(?:map|directions)$/,
        )?.[1];
        selection = id
            ? safeDriverSelection({
                  ...safeDriverSelection(stored),
                  assignment: id,
              })
            : safeDriverSelection(stored);
    }
    return selection ? base + '?' + new URLSearchParams(selection) : base;
}
