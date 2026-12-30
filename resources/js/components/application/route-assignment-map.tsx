import { divIcon, type LatLngTuple } from 'leaflet';
import 'leaflet/dist/leaflet.css';
import './route-assignment-map.css';
import { useEffect, useState } from 'react';
import {
    MapContainer,
    Marker,
    Polyline,
    Popup,
    TileLayer,
    Tooltip,
    useMap,
} from 'react-leaflet';
import { manufacturingPoint } from '@/lib/manufacturing-location';
import { useRoadRoutePreview } from '@/hooks/use-road-route-preview';
import { Button } from '@/components/ui/button';
import type { RoutePoint, RouteWorker } from '@/types/route-planning';

type Props = {
    company: RoutePoint;
    workers: RouteWorker[];
    selected: string[];
    onToggle?: (id: string) => void;
    assignmentId?: string;
    editingAssignmentId?: string;
    completed?: boolean;
    fixedView?: boolean;
    initialPreview?: {
        geometry: { type: string; coordinates: [number, number][] };
        distance_km: number;
        duration_seconds: number;
    };
};

export function fitPointsKey(
    company: RoutePoint,
    workers: RouteWorker[],
    road: LatLngTuple[] = [],
): string {
    return JSON.stringify([
        [company.latitude, company.longitude],
        ...workers.flatMap((worker) => {
            const point = manufacturingPoint(worker.latitude, worker.longitude);
            return point ? [[point.latitude, point.longitude]] : [];
        }),
        ...road,
    ]);
}

function FitMap({
    pointsKey,
    fixedView,
}: {
    pointsKey: string;
    fixedView: boolean;
}) {
    const map = useMap();
    useEffect(() => {
        const fit = () => {
            map.invalidateSize(fixedView ? { pan: false } : undefined);
            map.fitBounds(JSON.parse(pointsKey) as LatLngTuple[], {
                padding: [35, 35],
                maxZoom: 15,
                ...(fixedView ? { animate: false } : {}),
            });
        };
        const frame = requestAnimationFrame(fit);
        const observer = new ResizeObserver(fit);
        observer.observe(map.getContainer());
        return () => {
            cancelAnimationFrame(frame);
            observer.disconnect();
        };
    }, [map, pointsKey, fixedView]);
    return null;
}

const workerPinPath =
    '<path d="M12 29.5S1.5 17 1.5 11.5a10.5 10.5 0 0 1 21 0C22.5 17 12 29.5 12 29.5Z" fill="currentColor" stroke="white" stroke-width="1" stroke-linejoin="round"/>';
const houseSymbol =
    '<path d="m6.5 10.5 5.5-4.2 5.5 4.2v1.3H16v4.8h-3v-3.4h-2v3.4H8v-4.8H6.5Z" fill="white"/>';

export function workerIcon(sequence: number | null, completed = false) {
    const number =
        sequence === null
            ? ''
            : `<text class="route-stop-number" x="12" y="22" text-anchor="middle" fill="white">${sequence}</text>`;
    return divIcon({
        className: '',
        html: `<span class="route-worker-pin ${completed ? 'is-completed' : sequence === null ? '' : 'is-selected'}"><svg viewBox="0 0 24 30" aria-hidden="true">${workerPinPath}${houseSymbol}${number}</svg></span>`,
        iconSize: [22, 28],
        iconAnchor: [11, 28],
        popupAnchor: [0, -25],
    });
}
export const warehouseIcon = divIcon({
    className: '',
    html: '<span class="route-warehouse-pin"><span class="route-warehouse-pulse"></span><svg viewBox="0 0 26 32" aria-hidden="true"><path d="M13 31.5S1.5 18.5 1.5 12a11.5 11.5 0 0 1 23 0C24.5 18.5 13 31.5 13 31.5Z" fill="currentColor" stroke="white" stroke-width="1" stroke-linejoin="round"/><path d="m6 11 7-4 7 4v8H6Z" fill="white"/><path d="M10 13h6v6h-6z" fill="currentColor"/><path d="M10 15h6m-6 2h6" stroke="white" stroke-width=".9"/></svg></span>',
    iconSize: [26, 30],
    iconAnchor: [13, 30],
    popupAnchor: [0, -28],
});

function WorkerMarkers({ workers, selected, onToggle, completed }: Props) {
    return workers.map((worker) => {
        const point = manufacturingPoint(worker.latitude, worker.longitude);
        if (!point) return null;
        const order = selected.indexOf(worker.user_id);
        const sequence = order < 0 ? null : (worker.stop_sequence ?? order + 1);
        return (
            <Marker
                key={worker.user_id}
                position={[point.latitude, point.longitude]}
                icon={workerIcon(
                    sequence,
                    completed === true && worker.visit_status === 'completed',
                )}
                zIndexOffset={sequence === null ? 0 : 500}
                title={`${sequence === null ? 'Unselected' : `Stop ${sequence}`}: ${worker.name}`}
                eventHandlers={
                    onToggle ? { click: () => onToggle(worker.user_id) } : {}
                }
            >
                <Tooltip
                    permanent={false}
                    direction="top"
                    offset={[0, -30]}
                    opacity={1}
                    className="route-worker-label"
                >
                    <span>{worker.name}</span>
                </Tooltip>
                <Popup
                    autoPan={false}
                    closeOnClick
                    className="route-worker-popup"
                >
                    <p className="font-semibold">{worker.name}</p>
                    <span>{worker.employee_code}</span>
                    {sequence !== null && <p>Stop {sequence}</p>}
                </Popup>
            </Marker>
        );
    });
}

export default function RouteAssignmentMap({
    company,
    workers,
    selected,
    onToggle,
    assignmentId,
    editingAssignmentId,
    completed = false,
    initialPreview,
    fixedView = false,
}: Props) {
    const [tileError, setTileError] = useState(false);
    const requestedRoad = useRoadRoutePreview(
        initialPreview ? [] : selected,
        assignmentId,
        editingAssignmentId,
    );
    const road = initialPreview
        ? {
              ...requestedRoad,
              data: initialPreview,
              loading: false,
              error: undefined,
          }
        : requestedRoad;
    const line: LatLngTuple[] =
        road.data?.geometry.coordinates.map(([longitude, latitude]) => [
            latitude,
            longitude,
        ]) ?? [];
    return (
        <div className="space-y-3">
            <MapContainer
                center={[company.latitude, company.longitude]}
                zoom={13}
                className="route-planning-map relative z-0 h-[48dvh] min-h-80 w-full rounded-xl border border-ash-200 lg:h-[58dvh]"
                aria-label="Route stop-order preview"
                {...(fixedView
                    ? {
                          dragging: false,
                          scrollWheelZoom: false,
                          doubleClickZoom: false,
                          touchZoom: false,
                          boxZoom: false,
                          keyboard: false,
                          zoomControl: false,
                      }
                    : {})}
            >
                <TileLayer
                    url="https://tile.openstreetmap.org/{z}/{x}/{y}.png"
                    attribution='&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'
                    maxZoom={19}
                    eventHandlers={{ tileerror: () => setTileError(true) }}
                />
                <FitMap
                    pointsKey={fitPointsKey(
                        company,
                        workers,
                        fixedView ? line : [],
                    )}
                    fixedView={fixedView}
                />
                <Marker
                    position={[company.latitude, company.longitude]}
                    icon={warehouseIcon}
                    title="Company warehouse — starting point"
                >
                    <Tooltip>Company warehouse — Start</Tooltip>
                </Marker>
                <WorkerMarkers
                    company={company}
                    workers={workers}
                    selected={selected}
                    onToggle={onToggle}
                    completed={completed}
                />
                {line.length > 1 && (
                    <Polyline
                        positions={line}
                        pathOptions={{
                            color: completed ? '#15803d' : '#102340',
                            weight: 3,
                        }}
                    />
                )}
            </MapContainer>
            <div aria-live="polite" className="space-y-2">
                {road.loading && (
                    <p role="status" className="text-sm text-ash-600">
                        Calculating road preview…
                    </p>
                )}
                {road.data && (
                    <dl className="grid grid-cols-2 gap-4 rounded-lg bg-brand-blue-light px-4 py-3 text-sm">
                        <div>
                            <dt className="text-xs text-ash-600">
                                Road distance
                            </dt>
                            <dd className="mt-1 font-semibold text-brand-blue">
                                {road.data.distance_km.toFixed(2)} km
                            </dd>
                        </div>
                        <div>
                            <dt className="text-xs text-ash-600">
                                Estimated driving time
                            </dt>
                            <dd className="mt-1 font-semibold text-brand-blue">
                                {Math.max(
                                    1,
                                    Math.round(road.data.duration_seconds / 60),
                                )}{' '}
                                min
                            </dd>
                        </div>
                    </dl>
                )}
                {road.error && (
                    <div className="flex items-start justify-between gap-2">
                        <p role="alert" className="text-sm text-brand-red">
                            {road.error}
                            {road.retryAt
                                ? ' Retry is available after the cooldown.'
                                : ''}
                        </p>
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            disabled={
                                !!road.retryAt && road.retryAt > Date.now()
                            }
                            onClick={road.retry}
                        >
                            Retry
                        </Button>
                    </div>
                )}
                {!selected.length && (
                    <p className="text-sm text-ash-600">
                        Add a stop to preview the driving route.
                    </p>
                )}
            </div>
            <p className="text-xs leading-relaxed text-ash-600">
                Road preview: openrouteservice / OpenStreetMap. Estimates follow
                your stop order; they are not payable kilometres.
            </p>
            <div className="flex flex-wrap gap-4 text-xs text-ash-600">
                <span className="flex items-center gap-1.5">
                    <span
                        className="size-2 rounded-full bg-brand-red"
                        aria-hidden="true"
                    />
                    Warehouse
                </span>
                <span className="flex items-center gap-1.5">
                    <span
                        className="size-2 rounded-full bg-brand-blue"
                        aria-hidden="true"
                    />
                    Selected / numbered
                </span>
                <span className="flex items-center gap-1.5">
                    <span
                        className="size-2 rounded-full bg-ash-400"
                        aria-hidden="true"
                    />
                    Available Workers
                </span>
            </div>
            {tileError && (
                <p role="alert" className="text-sm text-brand-red">
                    Map tiles could not load. Check your internet connection.
                    Stop selection is still available.
                </p>
            )}
        </div>
    );
}
