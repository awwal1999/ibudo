export type Option = { value: string; label: string };

export type PropertySummary = {
    id: number;
    name: string;
    address: string;
    type_label: string;
    units_count: number;
};

export type PropertyDetail = {
    id: number;
    name: string;
    address: string;
    type: string;
    type_label: string;
};

export type UnitRow = {
    id: number;
    label: string;
    occupied: boolean;
    tenant_name: string | null;
    lease_id: number | null;
};

export type TenantSummary = {
    id: number;
    name: string;
    phone: string;
    has_account: boolean;
};

export type TenantDetail = TenantSummary & {
    email: string | null;
};

export type Money = { amount: number; currency: string };

export type LeaseRow = {
    id: number;
    unit_label: string;
    property_name: string;
    starts_on: string;
    ends_on: string;
    terminated_on: string | null;
    cancelled: boolean;
    default_last_day: string;
    min_last_day: string;
    period_label: string;
    rent: Money;
    status: 'upcoming' | 'active' | 'ended';
    status_label: string;
    can_end: boolean;
    can_change_last_day: boolean;
    can_manage: boolean;
};

export type SelectOption = { id: number; label: string };

export type TenantInvite = {
    sent_on: string | null;
    expires_on: string;
    expired: boolean;
};

export type Home = {
    cancelled: boolean;
    lease_id: number;
    landlord_name: string;
    property_name: string;
    property_address: string;
    unit_label: string;
    starts_on: string;
    ends_on: string;
    rent: Money;
    period_label: string;
    status: 'upcoming' | 'active' | 'ended';
    status_label: string;
};
