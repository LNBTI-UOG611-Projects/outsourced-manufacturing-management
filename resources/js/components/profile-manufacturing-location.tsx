import ManufacturingLocationPicker from '@/components/manufacturing-location-picker';
import ProfileSection from '@/components/profile-section';
import { manufacturingPoint } from '@/lib/manufacturing-location';
import type { WorkerProfile } from '@/types/profile';

export default function ProfileManufacturingLocation({
    worker,
    canEdit,
}: {
    worker: WorkerProfile;
    canEdit: boolean;
}) {
    const hasLocation =
        manufacturingPoint(worker.latitude, worker.longitude) !== null;
    return (
        <ProfileSection
            title="Manufacturing Location"
            id="manufacturing-location"
        >
            <p className="text-sm text-ash-600">
                {worker.address} - {worker.zone_name}
            </p>
            {!hasLocation && (
                <p className="text-sm font-medium text-brand-red">
                    Location required. Update your manufacturing location to
                    verify your account.
                </p>
            )}
            {hasLocation && (
                <p className="text-sm text-green-700">Location recorded</p>
            )}
            <ManufacturingLocationPicker worker={worker} disabled={!canEdit} />

            {!canEdit && (
                <p className="text-sm text-brand-red">
                    Establish your password and verify your email before
                    updating verification details.
                </p>
            )}
        </ProfileSection>
    );
}
