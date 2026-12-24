const pending = new Map<string, Promise<[number, number][]>>();

/** Share in-flight reads across effect replays. Failures require an explicit retry. */
export function journeyDirections(
    assignment: string,
    destination?: string,
): Promise<[number, number][]> {
    const identity = assignment + ':' + (destination ?? '');
    const existing = pending.get(identity);
    if (existing) return existing;
    const request = (async () => {
        const response = await fetch(
            `/driver/routes/${assignment}/directions` +
                (destination
                    ? '?destination=' + encodeURIComponent(destination)
                    : ''),
            {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            },
        ).catch(() => {
            throw Error(
                'Road directions could not load. Check your connection and retry.',
            );
        });
        const data = (await response.json().catch(() => {
            throw Error('Road directions are unavailable. Please retry.');
        })) as {
            geometry?: { coordinates: [number, number][] };
            message?: string;
        };
        if (!response.ok || !data.geometry)
            throw Error(
                data.message ??
                    'Road directions are unavailable. Please retry.',
            );
        return data.geometry.coordinates;
    })();
    pending.set(identity, request);
    void request.then(
        () => pending.delete(identity),
        () => pending.delete(identity),
    );
    return request;
}
