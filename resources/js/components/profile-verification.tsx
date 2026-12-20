import { Form, useForm, usePage } from '@inertiajs/react';
import type { Auth } from '@/types/auth';
import { useState } from 'react';
import { Pencil, UserRound } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { location, photo, upload } from '@/routes/onboarding';
import { useProfilePhotoUpload } from '@/hooks/use-profile-photo-upload';

export type WorkerProfile = {
    address: string;
    zone_name: string;
    latitude: string | number | null;
    longitude: string | number | null;
};

export default function ProfileVerification({
    hasPhoto,
    worker,
    canEdit,
    section,
    name,
    role,
}: {
    hasPhoto: boolean;
    worker: WorkerProfile | null;
    canEdit: boolean;
    section: 'photo' | 'location';
    name?: string;
    role?: string;
}) {
    const { auth } = usePage<{ auth: Auth }>().props;
    const photoRequired =
        auth.user.role === 'admin' || auth.profile_photo_required;
    const [version, setVersion] = useState(0);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const { photoError, validatePhoto, handlePhotoHttpException } =
        useProfilePhotoUpload();
    const coordinates = useForm({ latitude: 0, longitude: 0 });
    const hasLocation =
        worker !== null &&
        worker.latitude !== null &&
        worker.longitude !== null &&
        Number.isFinite(Number(worker.latitude)) &&
        Number.isFinite(Number(worker.longitude)) &&
        Math.abs(Number(worker.latitude)) <= 90 &&
        Math.abs(Number(worker.longitude)) <= 180;
    function capture() {
        setError('');
        if (!window.isSecureContext || !navigator.geolocation) {
            setError(
                'Location capture requires HTTPS or localhost and a supported browser.',
            );
            return;
        }
        setBusy(true);
        navigator.geolocation.getCurrentPosition(
            ({ coords }) => {
                coordinates.transform(() => ({
                    latitude: coords.latitude,
                    longitude: coords.longitude,
                }));
                coordinates.post(location.url(), {
                    preserveScroll: true,
                    onFinish: () => setBusy(false),
                });
            },
            ({ code }) => {
                setBusy(false);
                setError(
                    code === 1
                        ? 'Allow location permission in your browser and try again.'
                        : code === 3
                          ? 'Location capture timed out. Try again.'
                          : 'Location is unavailable. Try again.',
                );
            },
            { enableHighAccuracy: true, timeout: 15000, maximumAge: 0 },
        );
    }

    return (
        <div className="space-y-6">
            {section === 'photo' && (
                <section className="space-y-3">
                    <div className="flex flex-wrap items-center gap-5">
                        {hasPhoto ? (
                            <img
                                src={photo.url({ query: { version } })}
                                alt="Your profile"
                                className="size-28 rounded-full object-cover shadow-sm ring-4 ring-white sm:size-32"
                            />
                        ) : (
                            <div className="grid size-28 place-items-center rounded-full bg-brand-blue-light text-brand-blue sm:size-32">
                                <UserRound
                                    aria-hidden="true"
                                    className="size-12"
                                />
                            </div>
                        )}
                        <div className="min-w-0">
                            {name && (
                                <h1 className="text-2xl font-semibold tracking-tight break-words text-brand-blue sm:text-3xl">
                                    {name}
                                </h1>
                            )}
                            {role && (
                                <p className="mt-1 text-sm text-ash-500">
                                    {role}
                                </p>
                            )}
                            {!hasPhoto && photoRequired && (
                                <p className="mt-3 text-sm font-medium text-brand-red">
                                    Profile photo required. Add a photo to
                                    verify your account.
                                </p>
                            )}
                            <details className="mt-3">
                                <summary className="inline-flex cursor-pointer list-none items-center gap-2 rounded-md bg-brand-blue px-3 py-2 text-sm font-medium text-white hover:bg-brand-blue-hover [&::-webkit-details-marker]:hidden">
                                    <Pencil
                                        aria-hidden="true"
                                        className="size-4"
                                    />
                                    {hasPhoto
                                        ? 'Change picture'
                                        : 'Add picture'}
                                </summary>
                                <Form
                                    {...upload.form()}
                                    onHttpException={handlePhotoHttpException}
                                    options={{ preserveScroll: true }}
                                    resetOnSuccess
                                    onSuccess={() =>
                                        setVersion((value) => value + 1)
                                    }
                                    className="space-y-3"
                                >
                                    {({ processing, errors }) => (
                                        <>
                                            <Label htmlFor="profile-photo">
                                                Profile photo (
                                                {photoRequired
                                                    ? 'Required'
                                                    : 'Optional'}
                                                )
                                            </Label>
                                            <p className="text-xs text-ash-500">
                                                JPG, PNG or WebP, up to 4 MB
                                            </p>
                                            <Input
                                                id="profile-photo"
                                                name="photo"
                                                type="file"
                                                onChange={validatePhoto}
                                                accept="image/jpeg,image/png,image/webp"
                                                required
                                                disabled={
                                                    !canEdit || processing
                                                }
                                            />
                                            {(photoError || errors.photo) && (
                                                <p
                                                    role="alert"
                                                    className="text-sm text-brand-red"
                                                >
                                                    {photoError || errors.photo}
                                                </p>
                                            )}
                                            <Button
                                                type="submit"
                                                disabled={
                                                    !canEdit || processing
                                                }
                                            >
                                                {hasPhoto
                                                    ? 'Update picture'
                                                    : 'Upload picture'}
                                            </Button>
                                        </>
                                    )}
                                </Form>
                            </details>
                        </div>
                    </div>
                </section>
            )}
            {section === 'location' && worker && (
                <section className="space-y-3">
                    <h2 className="font-semibold text-brand-blue">
                        Manufacturing location
                    </h2>
                    <p className="text-sm text-ash-600">
                        {worker.address} - {worker.zone_name}
                    </p>
                    {!hasLocation && (
                        <p className="text-sm font-medium text-brand-red">
                            Location required. Update your manufacturing
                            location to verify your account.
                        </p>
                    )}
                    {hasLocation && (
                        <p className="text-sm text-green-700">
                            Location recorded
                        </p>
                    )}
                    <Button
                        type="button"
                        disabled={!canEdit || busy}
                        onClick={capture}
                    >
                        {busy ? 'Capturing...' : 'Capture my location'}
                    </Button>
                    {(error ||
                        coordinates.errors.latitude ||
                        coordinates.errors.longitude) && (
                        <p role="alert" className="text-sm text-brand-red">
                            {error ||
                                coordinates.errors.latitude ||
                                coordinates.errors.longitude}
                        </p>
                    )}
                </section>
            )}
            {!canEdit && (
                <p className="text-sm text-brand-red">
                    Establish your password and verify your email before
                    updating verification details.
                </p>
            )}
        </div>
    );
}
