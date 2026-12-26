import AccountSecurity from '@/components/account-security';
import ProfileHeader from '@/components/profile-header';
import ProfileInformation from '@/components/profile-information';
import ProfileManufacturingLocation from '@/components/profile-manufacturing-location';
import ProfileSection from '@/components/profile-section';
import WorkerQualificationsSection from '@/components/worker-qualifications-section';
import type { User } from '@/types/auth';
import type { ProfileData } from '@/types/profile';

export default function MyProfileContent({
    user,
    photoRequired,
    ...profile
}: ProfileData & { user: User; photoRequired: boolean }) {
    const canEditVerification = Boolean(
        user.email_verified_at && profile.passwordEstablished,
    );
    const worker = user.role === 'outside_worker' ? profile.worker : null;
    const driver = user.role === 'delivery_staff' ? profile.driver : null;
    return (
        <div
            className="relative isolate min-w-0 space-y-5"
            data-slot="my-profile"
        >
            <ProfileHeader
                user={user}
                hasPhoto={profile.hasPhoto}
                photoRequired={photoRequired}
                canEdit={canEditVerification}
            />
            <ProfileInformation
                user={user}
                staff={profile.staff}
                worker={worker}
                driver={driver}
                mustVerifyEmail={profile.mustVerifyEmail}
                status={profile.status}
            />
            {worker && (
                <ProfileManufacturingLocation
                    worker={worker}
                    canEdit={canEditVerification}
                />
            )}
            {user.role === 'outside_worker' && (
                <WorkerQualificationsSection
                    qualifications={profile.qualifications ?? []}
                />
            )}
            {user.email_verified_at && (
                <ProfileSection title="Security" id="security">
                    <AccountSecurity
                        passwordRules={profile.passwordRules}
                        twoFactorStatus={profile.twoFactorStatus}
                    />
                </ProfileSection>
            )}
        </div>
    );
}
