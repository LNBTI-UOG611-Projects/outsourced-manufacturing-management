import { useForm } from '@inertiajs/react';
import { Crosshair, LoaderCircle, MapPin, RotateCcw } from 'lucide-react';
import { lazy, Suspense, useEffect, useRef, useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    manufacturingPoint,
    type ManufacturingPoint,
} from '@/lib/manufacturing-location';
import { location } from '@/routes/onboarding';

const LocationMap = lazy(
    () => import('@/components/manufacturing-location-map'),
);

type SavedLocation = {
    latitude: string | number | null;
    longitude: string | number | null;
};

function LocationEditor({
    saved,
    close,
}: {
    saved: SavedLocation;
    close: () => void;
}) {
    const initial = manufacturingPoint(saved.latitude, saved.longitude);
    const coordinates = useForm({
        latitude: initial ? String(initial.latitude) : '',
        longitude: initial ? String(initial.longitude) : '',
    });
    const [point, setPoint] = useState(initial);
    const [accuracy, setAccuracy] = useState<number | null>(null);
    const [locating, setLocating] = useState(false);
    const [attemptedGps, setAttemptedGps] = useState(false);
    const [error, setError] = useState('');
    const attempt = useRef(0);

    useEffect(
        () => () => {
            attempt.current += 1;
        },
        [],
    );

    function select(
        next: ManufacturingPoint,
        gpsAccuracy: number | null = null,
    ) {
        const valid = manufacturingPoint(next.latitude, next.longitude);
        if (!valid) return;
        pointSelected(valid, gpsAccuracy);
    }

    function pointSelected(
        next: ManufacturingPoint,
        gpsAccuracy: number | null,
    ) {
        attempt.current += 1;
        setLocating(false);
        setPoint(next);
        setAccuracy(gpsAccuracy);
        setError('');
        coordinates.setData({
            latitude: next.latitude.toFixed(6),
            longitude: next.longitude.toFixed(6),
        });
        coordinates.clearErrors();
    }

    function locate() {
        const current = ++attempt.current;
        setAttemptedGps(true);
        setError('');
        if (!window.isSecureContext || !navigator.geolocation) {
            setError(
                'GPS requires HTTPS or localhost and a supported browser. You can still select your location manually on the map.',
            );
            return;
        }
        setLocating(true);
        navigator.geolocation.getCurrentPosition(
            ({ coords }) => {
                if (current === attempt.current)
                    select(
                        {
                            latitude: coords.latitude,
                            longitude: coords.longitude,
                        },
                        coords.accuracy,
                    );
            },
            ({ code }) => {
                if (current !== attempt.current) return;
                setLocating(false);
                setError(
                    code === 1
                        ? 'Location access was denied. Select your home or workshop on the map, or allow location access in your browser settings and retry.'
                        : code === 3
                          ? 'GPS timed out. Retry GPS or select your location manually on the map.'
                          : 'GPS is unavailable. Retry GPS or select your location manually on the map.',
                );
            },
            { enableHighAccuracy: true, timeout: 15000, maximumAge: 0 },
        );
    }

    function editCoordinate(field: 'latitude' | 'longitude', value: string) {
        attempt.current += 1;
        setLocating(false);
        coordinates.setData(field, value);
        coordinates.clearErrors(field);
        setError('');
        setPoint(
            manufacturingPoint(
                field === 'latitude' ? value : coordinates.data.latitude,
                field === 'longitude' ? value : coordinates.data.longitude,
            ),
        );
        setAccuracy(null);
    }

    const valid = manufacturingPoint(
        coordinates.data.latitude,
        coordinates.data.longitude,
    );
    return (
        <form
            className="flex min-h-0 flex-col gap-4 overflow-hidden"
            onSubmit={(event) => {
                event.preventDefault();
                if (!valid || coordinates.processing || locating) return;
                coordinates.post(location.url(), {
                    preserveScroll: true,
                    onSuccess: close,
                });
            }}
        >
            <div className="min-h-0 space-y-4 overflow-y-auto pr-1">
                <div className="flex flex-wrap items-center gap-3">
                    <Button
                        type="button"
                        onClick={locate}
                        disabled={locating || coordinates.processing}
                        className="bg-brand-blue text-white hover:bg-brand-blue-hover"
                    >
                        {locating ? (
                            <LoaderCircle
                                className="size-4 animate-spin"
                                aria-hidden="true"
                            />
                        ) : attemptedGps ? (
                            <RotateCcw className="size-4" aria-hidden="true" />
                        ) : (
                            <Crosshair className="size-4" aria-hidden="true" />
                        )}
                        {locating
                            ? 'Finding your location…'
                            : attemptedGps
                              ? 'Retry GPS'
                              : 'Allow Location Access'}
                    </Button>
                    <span role="status" className="text-sm text-ash-600">
                        {locating
                            ? 'Waiting for browser GPS. You may also choose a point manually.'
                            : 'Tap the map or drag the pin to your exact manufacturing site.'}
                    </span>
                </div>
                {error && (
                    <p
                        role="alert"
                        className="rounded-lg bg-brand-red-light p-3 text-sm text-brand-red"
                    >
                        {error}
                    </p>
                )}
                <Suspense
                    fallback={
                        <div
                            role="status"
                            className="grid h-64 place-items-center rounded-xl bg-ash-100 text-brand-blue"
                        >
                            Loading map…
                        </div>
                    }
                >
                    <LocationMap
                        point={point}
                        onSelect={select}
                        disabled={coordinates.processing}
                    />
                </Suspense>
                <p className="text-xs text-ash-600">
                    The initial map view is for navigation only. No location is
                    saved until you choose a point and confirm.
                </p>
                <div className="grid grid-cols-2 gap-3">
                    {(['latitude', 'longitude'] as const).map((field) => (
                        <div key={field} className="space-y-1.5">
                            <Label
                                htmlFor={`manufacturing-${field}`}
                                className="text-brand-blue"
                            >
                                {field === 'latitude'
                                    ? 'Latitude'
                                    : 'Longitude'}
                            </Label>
                            <Input
                                id={`manufacturing-${field}`}
                                type="number"
                                step="any"
                                min={field === 'latitude' ? -90 : -180}
                                max={field === 'latitude' ? 90 : 180}
                                placeholder="Not selected"
                                value={coordinates.data[field]}
                                onChange={(event) =>
                                    editCoordinate(field, event.target.value)
                                }
                                disabled={coordinates.processing}
                                required
                                className="border-ash-200 bg-white text-soft-black"
                            />
                        </div>
                    ))}
                </div>
                {accuracy !== null && (
                    <p role="status" className="text-sm text-ash-600">
                        GPS accuracy: approximately {Math.round(accuracy)}{' '}
                        metres. Check the pin before saving.
                    </p>
                )}
                {(coordinates.errors.latitude ||
                    coordinates.errors.longitude) && (
                    <p role="alert" className="text-sm text-brand-red">
                        {coordinates.errors.latitude ||
                            coordinates.errors.longitude}
                    </p>
                )}
            </div>
            <div className="flex shrink-0 flex-col-reverse gap-2 border-t border-ash-200 pt-4 sm:flex-row sm:justify-end">
                <Button
                    type="button"
                    variant="outline"
                    onClick={close}
                    disabled={coordinates.processing}
                    className="border-ash-200 bg-white text-brand-blue hover:bg-ash-100"
                >
                    Cancel
                </Button>
                <Button
                    type="submit"
                    disabled={!valid || coordinates.processing || locating}
                    className="bg-brand-blue text-white hover:bg-brand-blue-hover"
                >
                    {coordinates.processing
                        ? 'Saving…'
                        : 'Confirm & Save Location'}
                </Button>
            </div>
        </form>
    );
}

export default function ManufacturingLocationPicker({
    worker,
    disabled = false,
}: {
    worker: SavedLocation;
    disabled?: boolean;
}) {
    const [open, setOpen] = useState(false);
    const saved = manufacturingPoint(worker.latitude, worker.longitude);
    return (
        <>
            <Button
                type="button"
                onClick={() => setOpen(true)}
                disabled={disabled}
                className="bg-brand-blue text-white hover:bg-brand-blue-hover"
            >
                <MapPin className="size-4" aria-hidden="true" />
                {saved
                    ? 'Update Manufacturing Location'
                    : 'Capture My Location'}
            </Button>
            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent className="application-shell flex max-h-[92dvh] flex-col overflow-hidden rounded-2xl border-ash-200 bg-white p-5 text-soft-black shadow-xl sm:max-w-3xl sm:p-6 [&>button]:text-ash-500">
                    <DialogHeader className="shrink-0 text-left">
                        <DialogTitle className="pr-8 text-xl font-semibold text-brand-blue">
                            Manufacturing Location
                        </DialogTitle>
                        <DialogDescription className="text-sm leading-relaxed text-ash-600">
                            Please complete this at your actual home or workshop
                            where manufacturing takes place. Your location will
                            be used to plan deliveries and calculate road
                            distances.
                        </DialogDescription>
                    </DialogHeader>
                    {open && (
                        <LocationEditor
                            saved={worker}
                            close={() => setOpen(false)}
                        />
                    )}
                </DialogContent>
            </Dialog>
        </>
    );
}
