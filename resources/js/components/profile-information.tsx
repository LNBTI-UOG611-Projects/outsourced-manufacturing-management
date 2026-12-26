import { Pencil } from 'lucide-react';
import { useState } from 'react';
import DetailGrid from '@/components/accounts/detail-grid';
import ProfilePersonalEditor from '@/components/profile-personal-editor';
import ProfileSection from '@/components/profile-section';
import { Button } from '@/components/ui/button';
import { formatAccountDetail } from '@/lib/account-details';
import type { User } from '@/types/auth';
import type { ProfileData } from '@/types/profile';

export type ProfileInformationProps = Pick<
    ProfileData,
    'staff' | 'worker' | 'driver' | 'mustVerifyEmail' | 'status'
> & { user: User };

export default function ProfileInformation(props: ProfileInformationProps) {
    const [editing, setEditing] = useState(false);
    const { user, staff, worker, driver } = props;
    const fields = [
        ['Email address', user.email],
        [
            'Employee code',
            staff?.employee_code ??
                (user.role === 'admin' ? 'Not required' : null),
        ],
        ['Contact number', staff?.contact_no],
        ['NIC', staff?.nic],
        ...(user.role === 'delivery_staff' && driver
            ? [
                  ['Assigned zone', driver.zone_name],
                  ['Driving licence', driver.licence_no],
              ]
            : []),
        ...(user.role === 'outside_worker' && worker
            ? [
                  ['Assigned zone', worker.zone_name],
                  ['Manufacturing address', worker.address],
              ]
            : []),
    ];
    return (
        <ProfileSection
            title="Personal Information"
            id="personal-information"
            actions={
                <Button
                    type="button"
                    size="sm"
                    onClick={() => setEditing(true)}
                >
                    <Pencil aria-hidden="true" className="size-4" />
                    Edit
                </Button>
            }
        >
            <DetailGrid
                fields={fields.map(([label, value]) => ({
                    label: String(label),
                    value: formatAccountDetail(value),
                }))}
            />
            <ProfilePersonalEditor
                {...props}
                open={editing}
                onOpenChange={setEditing}
            />
        </ProfileSection>
    );
}
