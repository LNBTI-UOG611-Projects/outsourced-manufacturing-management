export function capacityWeekPeriod(start: string) {
    const end = new Date(`${start}T12:00:00Z`);
    end.setUTCDate(end.getUTCDate() + 7);
    return { start, end: end.toISOString().slice(0, 10) };
}

export function capacitySliderValue(value: number): number {
    if (!Number.isFinite(value)) return 100;
    return Math.max(5, Math.min(100, Math.round(value / 5) * 5));
}

export function requestedCapacity(value: number, unavailable: boolean): string {
    return unavailable ? '0.00' : capacitySliderValue(value).toFixed(2);
}

export function capacityRequestTime(value: string | null): string {
    if (!value) return 'Not recorded';
    const date = new Date(value);
    if (Number.isNaN(date.getTime())) return 'Not recorded';
    return new Intl.DateTimeFormat('en-GB', {
        dateStyle: 'medium',
        timeStyle: 'short',
        timeZone: 'Asia/Colombo',
    }).format(date);
}

export function canReviewCapacityRequest(
    status: string,
    week: string,
    upcoming: string,
) {
    return status === 'pending' && week === upcoming;
}
