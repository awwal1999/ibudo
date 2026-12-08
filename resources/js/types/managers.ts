import type { Option } from './portfolio';

export type ManagerRow = {
    id: number;
    name: string;
    phone: string;
    scope_label: string;
    property_names: string[];
    permission_labels: string[];
};

export type ManagerInviteRow = {
    id: number;
    phone: string;
    scope_label: string;
    sent_on: string | null;
    expires_on: string;
    expired: boolean;
};

export type ManagerAccess = {
    scope: string;
    property_ids: number[];
    permissions: string[];
};

export type ManagerFormOptions = {
    properties: { id: number; name: string }[];
    permissions: Option[];
    scopes: Option[];
};
