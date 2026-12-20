export type UserRole =
    | 'admin'
    | 'manager'
    | 'supervisor'
    | 'delivery_staff'
    | 'outside_worker';

export type User = {
    user_id: string;
    role: UserRole;
    account_status: 'active' | 'deactivated';
    profile_pic: string | null;
    name: string;
    email: string;
    avatar?: string;
    email_verified_at: string | null;
    two_factor_confirmed_at?: string | null;
    [key: string]: unknown;
};

export type Auth = {
    profile_photo_required: boolean;
    user: User;
};
