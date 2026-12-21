import { Form, Head, Link, usePage } from '@inertiajs/react';
import type { Auth } from '@/types/auth';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { logout } from '@/routes';
import { complete, photo, upload } from '@/routes/onboarding';
import { notice, send } from '@/routes/verification';
import { useProfilePhotoUpload } from '@/hooks/use-profile-photo-upload';
import ManufacturingLocationPicker from '@/components/manufacturing-location-picker';
import { manufacturingPoint } from '@/lib/manufacturing-location';

type Worker = {
    address: string;
    zone_name: string;
    latitude: number | string | null;
    longitude: number | string | null;
};

export default function CompleteAccount({
    verified,
    passwordEstablished,
    hasPhoto,
    worker,
    isWorker,
}: {
    verified: boolean;
    passwordEstablished: boolean;
    hasPhoto: boolean;
    worker: Worker | null;
    isWorker: boolean;
}) {
    const [verificationSent, setVerificationSent] = useState(false);
    const { auth } = usePage<{ auth: Auth }>().props;
    const photoRequired = auth.profile_photo_required;
    const [photoVersion, setPhotoVersion] = useState(0);
    const { photoError, validatePhoto, handlePhotoHttpException } =
        useProfilePhotoUpload();
    const canEdit = verified && passwordEstablished;
    const hasLocation =
        worker !== null &&
        manufacturingPoint(worker.latitude, worker.longitude) !== null;

    return (
        <main className="min-h-dvh bg-ash-100 p-4 text-soft-black sm:p-8">
            <Head title="Complete your account" />
            <div className="mx-auto max-w-xl space-y-6 rounded-2xl bg-white p-5 shadow-lg sm:p-8">
                <header className="space-y-2">
                    <h1 className="text-2xl font-semibold tracking-tight text-brand-blue sm:text-3xl">
                        Complete your account
                    </h1>
                    <p className="text-sm text-ash-600">
                        Complete the required steps to open your workspace.
                    </p>
                </header>
                <section className="space-y-2 border-t pt-4">
                    <h2 className="font-semibold">Password</h2>
                    <p className="text-sm text-ash-600">
                        {passwordEstablished
                            ? 'Password established'
                            : 'Open your password setup link to establish your password.'}
                    </p>
                </section>
                <section className="space-y-2 border-t pt-4">
                    <h2 className="font-semibold">Email verification</h2>
                    {verified ? (
                        <p className="text-sm text-ash-600">Email verified</p>
                    ) : (
                        <>
                            <p className="text-sm text-ash-600">
                                Open the verification link in your email.
                            </p>
                            <Form
                                {...send.form()}
                                onSuccess={() => setVerificationSent(true)}
                                className="space-y-2"
                            >
                                {({ processing, errors }) => (
                                    <>
                                        <Button
                                            type="submit"
                                            variant="outline"
                                            disabled={processing}
                                        >
                                            Resend verification email
                                        </Button>
                                        {Object.values(errors).map((error) => (
                                            <p
                                                key={error}
                                                role="alert"
                                                className="text-sm text-brand-red"
                                            >
                                                {error}
                                            </p>
                                        ))}
                                    </>
                                )}
                            </Form>
                            {verificationSent && (
                                <p
                                    role="status"
                                    className="text-sm text-brand-blue"
                                >
                                    Verification email requested.
                                </p>
                            )}
                            <Link
                                href={notice.url()}
                                className="text-sm font-medium text-brand-blue underline"
                            >
                                Open verification page
                            </Link>
                        </>
                    )}
                </section>
                <section className="space-y-3 border-t pt-4">
                    <h2 className="font-semibold">
                        Profile picture (
                        {photoRequired ? 'Required' : 'Optional'})
                    </h2>
                    {hasPhoto && (
                        <img
                            className="size-16 rounded-full object-cover"
                            src={photo.url({
                                query: { version: photoVersion },
                            })}
                            alt="Your profile picture"
                        />
                    )}
                    <Form
                        {...upload.form()}
                        onHttpException={handlePhotoHttpException}
                        onSuccess={() => setPhotoVersion((value) => value + 1)}
                        resetOnSuccess
                        className="space-y-2"
                    >
                        {({ processing, errors }) => (
                            <>
                                <Label htmlFor="photo">
                                    Choose a JPG, PNG or WebP image up to 4 MB
                                </Label>
                                <Input
                                    id="photo"
                                    name="photo"
                                    type="file"
                                    onChange={validatePhoto}
                                    accept="image/jpeg,image/png,image/webp"
                                    required
                                    disabled={!canEdit || processing}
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
                                    variant="outline"
                                    disabled={!canEdit || processing}
                                >
                                    {hasPhoto
                                        ? 'Replace picture'
                                        : 'Upload picture'}
                                </Button>
                            </>
                        )}
                    </Form>
                </section>
                {isWorker && (
                    <section className="space-y-2 border-t pt-4">
                        <h2 className="font-semibold">
                            Manufacturing location
                        </h2>
                        {worker ? (
                            <>
                                <p className="text-sm text-ash-600">
                                    {worker.address}, {worker.zone_name}
                                </p>
                                <p
                                    role="status"
                                    className={`text-sm ${hasLocation ? 'text-brand-blue' : 'text-brand-red'}`}
                                >
                                    {hasLocation
                                        ? 'Coordinates saved.'
                                        : 'Location setup pending. Choose your manufacturing location to continue.'}
                                </p>
                                <ManufacturingLocationPicker
                                    worker={worker}
                                    disabled={!canEdit}
                                />
                            </>
                        ) : (
                            <p className="text-sm text-brand-red">
                                Contact your administrator to complete your
                                worker registration.
                            </p>
                        )}
                    </section>
                )}
                <Form {...complete.form()} className="space-y-2 border-t pt-4">
                    {({ processing, errors }) => (
                        <>
                            {errors.completion && (
                                <p
                                    role="alert"
                                    className="text-sm text-brand-red"
                                >
                                    {errors.completion}
                                </p>
                            )}
                            <Button
                                type="submit"
                                className="w-full"
                                disabled={
                                    !canEdit ||
                                    (photoRequired && !hasPhoto) ||
                                    (isWorker && !hasLocation) ||
                                    processing
                                }
                            >
                                Complete account
                            </Button>
                        </>
                    )}
                </Form>
                <Form {...logout.form()}>
                    <Button
                        type="submit"
                        variant="ghost"
                        className="w-full text-brand-red"
                    >
                        Log out
                    </Button>
                </Form>
            </div>
        </main>
    );
}
