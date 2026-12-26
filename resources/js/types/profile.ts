import type { TwoFactorStatus } from '@/components/two-factor-settings';
import type { Qualification } from '@/lib/worker-qualifications';

export type WorkerProfile = {
    address: string;
    zone_name: string;
    latitude: string | number | null;
    longitude: string | number | null;
};

export type ProfileData = {
    mustVerifyEmail: boolean;
    status?: string;
    staff: {
        employee_code: string;
        contact_no: string | null;
        nic: string | null;
    } | null;
    worker: WorkerProfile | null;
    driver: { licence_no: string | null; zone_name: string } | null;
    hasPhoto: boolean;
    passwordEstablished: boolean;
    passwordRules: string;
    twoFactorStatus: TwoFactorStatus | null;
    qualifications: Qualification[] | null;
};
