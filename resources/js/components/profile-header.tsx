import { Form } from '@inertiajs/react';
import { Pencil } from 'lucide-react';
import { useState } from 'react';
import AccountIdentity from '@/components/accounts/account-identity';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useProfilePhotoUpload } from '@/hooks/use-profile-photo-upload';
import { photo, upload } from '@/routes/onboarding';
import type { User } from '@/types/auth';

const roleLabels = {
    admin: 'Admin',
    manager: 'Manager',
    supervisor: 'Supervisor',
    delivery_staff: 'Delivery Staff',
    outside_worker: 'Outside Worker',
};

export default function ProfileHeader({
    user,
    hasPhoto,
    photoRequired,
    canEdit,
}: {
    user: User;
    hasPhoto: boolean;
    photoRequired: boolean;
    canEdit: boolean;
}) {
    const [version, setVersion] = useState(0);
    const { photoError, validatePhoto, handlePhotoHttpException } =
        useProfilePhotoUpload();
    return (
        <section aria-label="My profile" className="min-w-0">
            <AccountIdentity
                account={{
                    name: user.name,
                    email: user.email,
                    profile_pic: hasPhoto
                        ? photo.url({ query: { version } })
                        : null,
                }}
                roleLabel={roleLabels[user.role]}
                heading="h1"
                appearance="profile"
            >
                {!hasPhoto && photoRequired && (
                    <p className="mt-3 text-sm font-medium text-brand-red">
                        Profile photo required. Add a photo to verify your
                        account.
                    </p>
                )}
                <details className="mt-3">
                    <summary className="inline-flex cursor-pointer list-none items-center gap-2 rounded-md bg-brand-blue px-3 py-2 text-sm font-medium text-white hover:bg-brand-blue-hover [&::-webkit-details-marker]:hidden">
                        <Pencil aria-hidden="true" className="size-4" />
                        {hasPhoto ? 'Change picture' : 'Add picture'}
                    </summary>
                    <Form
                        {...upload.form()}
                        onHttpException={handlePhotoHttpException}
                        options={{ preserveScroll: true }}
                        resetOnSuccess
                        onSuccess={() => setVersion((value) => value + 1)}
                        className="space-y-3"
                    >
                        {({ processing, errors }) => (
                            <>
                                <Label htmlFor="profile-photo">
                                    Profile photo (
                                    {photoRequired ? 'Required' : 'Optional'})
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
                                    disabled={!canEdit || processing}
                                >
                                    {hasPhoto
                                        ? 'Update picture'
                                        : 'Upload picture'}
                                </Button>
                            </>
                        )}
                    </Form>
                </details>
                {!canEdit && (
                    <p className="mt-3 text-sm text-brand-red">
                        Establish your password and verify your email before
                        updating verification details.
                    </p>
                )}
            </AccountIdentity>
        </section>
    );
}
