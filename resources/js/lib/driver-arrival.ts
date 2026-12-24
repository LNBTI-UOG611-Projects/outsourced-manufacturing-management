export type ArrivalReading = {
    latitude: number;
    longitude: number;
    accuracy: number;
    captured_at: string;
};
export function locationDistance(
    a: { latitude: number; longitude: number },
    b: { latitude: number; longitude: number },
) {
    const radians = (value: number) => (value * Math.PI) / 180;
    const v =
        Math.sin(radians(b.latitude - a.latitude) / 2) ** 2 +
        Math.cos(radians(a.latitude)) *
            Math.cos(radians(b.latitude)) *
            Math.sin(radians(b.longitude - a.longitude) / 2) ** 2;
    return 6371000 * 2 * Math.asin(Math.sqrt(Math.min(1, Math.max(0, v))));
}
export function arrivalReadingEligible(
    reading: ArrivalReading | null,
    point: { latitude: number; longitude: number } | null,
    now = Date.now(),
) {
    if (!reading || !point) return false;
    const age = now - Date.parse(reading.captured_at);
    return (
        age >= 0 &&
        age <= 60000 &&
        reading.accuracy >= 0 &&
        reading.accuracy <= 50 &&
        locationDistance(reading, point) <= 100
    );
}
