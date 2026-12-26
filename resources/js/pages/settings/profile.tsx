import { Head, usePage } from '@inertiajs/react';
import MyProfileContent from '@/components/my-profile-content';
import { edit } from '@/routes/profile';
import type { Auth } from '@/types/auth';
import type { ProfileData } from '@/types/profile';

export default function Profile(props: ProfileData) {
    const { auth } = usePage<{ auth: Auth }>().props;
    return (
        <>
            <Head title="Profile settings" />
            <MyProfileContent
                {...props}
                user={auth.user}
                photoRequired={
                    auth.user.role === 'admin' || auth.profile_photo_required
                }
            />
        </>
    );
}

Profile.layout = {
    breadcrumbs: [{ title: 'Profile settings', href: edit() }],
};
