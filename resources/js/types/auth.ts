export type User = {
    id: number;
    name: string;
    phone: string;
    phone_verified_at: string | null;
    email: string | null;
    avatar?: string;
    email_verified_at: string | null;
    active_role: string | null;
    two_factor_enabled?: boolean;
    created_at: string;
    updated_at: string;
    [key: string]: unknown;
};

/** Mirrors App\Modules\Identity\Enums\Role. */
export type Role =
    | 'landlord'
    | 'manager'
    | 'tenant'
    | 'staff_support'
    | 'staff_finance'
    | 'staff_ops'
    | 'super_admin';

export type Auth = {
    user: User;
    roles: Role[];
    activeRole: Role | null;
};

export type TwoFactorSetupData = {
    svg: string;
    url: string;
};

export type TwoFactorSecretKey = {
    secretKey: string;
};

export type LandlordSummary = {
    id: number;
    display_name: string;
};

export type LandlordContext = LandlordSummary & {
    role: 'owner' | 'manager';
    permissions: string[];
    accessible: LandlordSummary[];
};
