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
