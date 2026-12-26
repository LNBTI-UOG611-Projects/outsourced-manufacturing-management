import QualificationList from '@/components/accounts/qualification-list';
import ProfileSection from '@/components/profile-section';
import type { Qualification } from '@/lib/worker-qualifications';

export default function WorkerQualificationsSection({
    qualifications,
}: {
    qualifications: Qualification[];
}) {
    return (
        <ProfileSection
            title="My Qualifications & Weekly Capacity"
            id="my-qualifications"
        >
            {qualifications.length > 0 ? (
                <QualificationList
                    qualifications={qualifications}
                    tone="soft"
                />
            ) : (
                <p className="text-sm text-ash-500">
                    No qualifications have been assigned yet.
                </p>
            )}
        </ProfileSection>
    );
}
