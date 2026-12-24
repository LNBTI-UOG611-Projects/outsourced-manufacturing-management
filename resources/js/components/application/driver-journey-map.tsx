import { divIcon, type LatLngTuple } from 'leaflet';
import 'leaflet/dist/leaflet.css';
import '@/components/application/route-assignment-map.css';
import { useEffect } from 'react';
import {
    CircleMarker,
    MapContainer,
    Marker,
    Polyline,
    TileLayer,
    Tooltip,
    useMap,
    ZoomControl,
} from 'react-leaflet';
import {
    workerIcon,
    warehouseIcon,
} from '@/components/application/route-assignment-map';
import type { DriverJourneyStop } from '@/types/driver-journey';

type Point = { latitude: number; longitude: number };
function Fit({ points }: { points: LatLngTuple[] }) {
    const map = useMap();
    const key = JSON.stringify(points);
    useEffect(() => {
        const frame = requestAnimationFrame(() => {
            map.invalidateSize();
            map.fitBounds(JSON.parse(key) as LatLngTuple[], {
                padding: [24, 24],
                maxZoom: 16,
                animate: false,
            });
        });
        let resizeFrame = 0;
        const observer = new ResizeObserver(() => {
            cancelAnimationFrame(resizeFrame);
            resizeFrame = requestAnimationFrame(() =>
                map.invalidateSize({ pan: false, animate: false }),
            );
        });
        observer.observe(map.getContainer());
        return () => {
            cancelAnimationFrame(frame);
            cancelAnimationFrame(resizeFrame);
            observer.disconnect();
        };
    }, [map, key]);
    return null;
}
export default function DriverJourneyMap({
    company,
    stops,
    current,
    geometry,
    position,
    onTileError,
}: {
    company: Point;
    stops: DriverJourneyStop[];
    current: string | null | undefined;
    geometry: [number, number][];
    position: Point | null;
    onTileError: () => void;
}) {
    const points: LatLngTuple[] = [
        [company.latitude, company.longitude],
        ...stops
            .filter((s) => s.latitude !== null && s.longitude !== null)
            .map(
                (s) => [Number(s.latitude), Number(s.longitude)] as LatLngTuple,
            ),
    ];
    return (
        <MapContainer
            center={points[0]}
            zoom={13}
            zoomControl={false}
            zoomAnimation={false}
            fadeAnimation={false}
            markerZoomAnimation={false}
            className="h-full w-full"
            aria-label="Approved journey road map"
        >
            <TileLayer
                url="https://tile.openstreetmap.org/{z}/{x}/{y}.png"
                attribution='&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'
                eventHandlers={{ tileerror: onTileError }}
            />
            <ZoomControl position="topright" />
            <Fit
                points={
                    geometry.length > 1
                        ? geometry.map(([lng, lat]) => [lat, lng])
                        : points
                }
            />
            <Marker position={points[0]} icon={warehouseIcon}>
                <Tooltip>Company warehouse - Start</Tooltip>
            </Marker>
            {stops
                .filter((s) => s.latitude !== null && s.longitude !== null)
                .map((stop) => (
                    <Marker
                        key={stop.stop_id}
                        position={[
                            Number(stop.latitude),
                            Number(stop.longitude),
                        ]}
                        icon={
                            stop.status === 'completed'
                                ? divIcon({
                                      className: '',
                                      html: '<span style="display:flex;align-items:center;justify-content:center;width:28px;height:28px;border-radius:50%;border:2px solid white;background:#15803d;box-shadow:0 1px 4px #0005"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="white" stroke-width="3" aria-hidden="true"><path d="m5 12 4 4L19 6"/></svg></span>',
                                      iconSize: [28, 28],
                                      iconAnchor: [14, 14],
                                  })
                                : workerIcon(stop.stop_sequence)
                        }
                    >
                        <Tooltip
                            permanent={stop.stop_id === current}
                            direction="top"
                        >
                            {stop.stop_sequence}. {stop.worker_name}
                            {stop.status === 'completed' ? ' - Completed' : ''}
                            {stop.stop_id === current
                                ? ' - Current destination'
                                : ''}
                        </Tooltip>
                    </Marker>
                ))}
            {geometry.length > 1 && (
                <Polyline
                    positions={geometry.map(([lng, lat]) => [lat, lng])}
                    pathOptions={{ color: '#102340', weight: 5, opacity: 0.85 }}
                />
            )}
            {position && (
                <CircleMarker
                    center={[position.latitude, position.longitude]}
                    radius={8}
                    pathOptions={{
                        color: 'white',
                        fillColor: '#2563eb',
                        fillOpacity: 1,
                        weight: 3,
                    }}
                >
                    <Tooltip>Your device location</Tooltip>
                </CircleMarker>
            )}
        </MapContainer>
    );
}
