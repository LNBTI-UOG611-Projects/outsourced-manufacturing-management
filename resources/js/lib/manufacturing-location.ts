export type ManufacturingPoint = { latitude: number; longitude: number };

export function manufacturingPoint(
    latitude: unknown,
    longitude: unknown,
): ManufacturingPoint | null {
    if (
        (typeof latitude !== 'number' && typeof latitude !== 'string') ||
        (typeof longitude !== 'number' && typeof longitude !== 'string') ||
        String(latitude).trim() === '' ||
        String(longitude).trim() === ''
    )
        return null;
    const lat = Number(latitude);
    const lng = Number(longitude);
    return Number.isFinite(lat) &&
        Number.isFinite(lng) &&
        Math.abs(lat) <= 90 &&
        Math.abs(lng) <= 180
        ? { latitude: lat, longitude: lng }
        : null;
}
