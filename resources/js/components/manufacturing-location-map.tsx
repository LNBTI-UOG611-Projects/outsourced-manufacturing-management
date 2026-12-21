import { divIcon, type Marker as LeafletMarker } from 'leaflet';
import 'leaflet/dist/leaflet.css';
import { useEffect, useState } from 'react';
import {
    MapContainer,
    Marker,
    TileLayer,
    useMap,
    useMapEvents,
} from 'react-leaflet';
import type { ManufacturingPoint } from '@/lib/manufacturing-location';

const pin = divIcon({
    className: '',
    html: '<svg width="34" height="44" viewBox="0 0 34 44" xmlns="http://www.w3.org/2000/svg"><path d="M17 42S2 25 2 17a15 15 0 1 1 30 0c0 8-15 25-15 25Z" fill="#a1353e" stroke="white" stroke-width="2"/><circle cx="17" cy="17" r="5" fill="white"/></svg>',
    iconSize: [34, 44],
    iconAnchor: [17, 42],
});

type Props = {
    point: ManufacturingPoint | null;
    onSelect: (point: ManufacturingPoint) => void;
    disabled: boolean;
};

function MapInteraction({ point, onSelect, disabled }: Props) {
    const map = useMap();
    useMapEvents({
        click(event) {
            if (!disabled) {
                const position = event.latlng.wrap();
                onSelect({ latitude: position.lat, longitude: position.lng });
            }
        },
    });

    useEffect(() => {
        if (point) {
            map.setView(
                [point.latitude, point.longitude],
                Math.max(map.getZoom(), 17),
            );
        }
    }, [map, point]);

    useEffect(() => {
        const observer = new ResizeObserver(() => map.invalidateSize());
        observer.observe(map.getContainer());
        const frame = requestAnimationFrame(() => map.invalidateSize());
        return () => {
            observer.disconnect();
            cancelAnimationFrame(frame);
        };
    }, [map]);

    return null;
}

export default function ManufacturingLocationMap(props: Props) {
    const [tileError, setTileError] = useState(false);
    return (
        <div className="space-y-2">
            <MapContainer
                center={
                    props.point
                        ? [props.point.latitude, props.point.longitude]
                        : [7.8, 80.7]
                }
                zoom={props.point ? 17 : 7}
                className="relative z-0 h-[32dvh] min-h-56 w-full rounded-xl border border-ash-200 sm:h-80"
                aria-label="Select your manufacturing location on the map"
            >
                <TileLayer
                    url="https://tile.openstreetmap.org/{z}/{x}/{y}.png"
                    attribution='&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'
                    maxZoom={19}
                    eventHandlers={{ tileerror: () => setTileError(true) }}
                />
                <MapInteraction {...props} />
                {props.point && (
                    <Marker
                        position={[props.point.latitude, props.point.longitude]}
                        icon={pin}
                        draggable={!props.disabled}
                        title="Manufacturing location: drag to adjust"
                        eventHandlers={{
                            dragend(event) {
                                const position = (event.target as LeafletMarker)
                                    .getLatLng()
                                    .wrap();
                                props.onSelect({
                                    latitude: position.lat,
                                    longitude: position.lng,
                                });
                            },
                        }}
                    />
                )}
            </MapContainer>
            {tileError && (
                <p role="alert" className="text-sm text-brand-red">
                    Map tiles could not load. Check your connection, retry GPS,
                    or enter your exact coordinates below.
                </p>
            )}
        </div>
    );
}
