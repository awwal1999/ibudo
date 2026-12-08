import type { Money } from './portfolio';

export type InvoiceStatus =
    | 'open'
    | 'partially_paid'
    | 'paid'
    | 'overdue'
    | 'void';

export type InvoiceLineRow = {
    id: number;
    type: 'rent' | 'dues' | 'late_fee' | 'one_off';
    type_label: string;
    name: string;
    amount: Money;
    paid_amount: Money;
    waived: boolean;
    can_waive: boolean;
};

export type InvoiceRow = {
    id: number;
    kind: 'period' | 'one_off';
    period_start: string | null;
    period_end: string | null;
    due_on: string;
    status: InvoiceStatus;
    status_label: string;
    total: Money;
    paid_amount: Money;
    outstanding: Money;
    lines: InvoiceLineRow[];
    can_void: boolean;
};

export type PaymentStatus = 'succeeded' | 'reversed';

export type PaymentRow = {
    id: number;
    paid_on: string;
    amount: Money;
    method_label: string;
    status: PaymentStatus;
    status_label: string;
    note: string | null;
    has_proof: boolean;
    recorded_by: string | null;
    reversal_reason: string | null;
    can_reverse: boolean;
};

export type ChargeTemplateRow = {
    id: number;
    name: string;
    amount: Money;
    amount_input: string;
    active: boolean;
};

export type LeaseAccount = {
    balance: Money;
    outstanding: Money;
    credit: Money;
};

export type LeaseDetail = {
    id: number;
    tenant: { id: number; name: string };
    unit_label: string;
    property_name: string;
    starts_on: string;
    ends_on: string;
    terminated_on: string | null;
    cancelled: boolean;
    billing_starts_on: string;
    period_label: string;
    rent: Money;
    status: 'upcoming' | 'active' | 'ended';
    status_label: string;
    late_fee: LateFeeSettings;
};

export type PaymentListRow = PaymentRow & {
    tenant_name: string;
    property_name: string;
    unit_label: string;
    lease_id: number;
};

export type Paginated<T> = {
    data: T[];
    current_page: number;
    last_page: number;
    total: number;
    prev_page_url: string | null;
    next_page_url: string | null;
};

export type LateFeeType = 'none' | 'flat' | 'percent';

export type LateFeeSettings = {
    type: LateFeeType;
    type_label: string;
    amount: Money | null;
    amount_input: string | null;
    percent: string | null;
    grace_days: number;
    recurring: boolean;
};

export type PaymentEventRow = {
    id: number;
    kind: 'on_time' | 'late' | 'partial' | 'overdue';
    kind_label: string;
    days_late: number;
    amount: Money;
    occurred_on: string;
    lease_id: number;
    unit_label: string;
    property_name: string;
};

export type PaymentHistory = {
    on_time: number;
    late: number;
    average_days_late: string | null;
    events: PaymentEventRow[];
};

export type CollectionsPeriod = {
    label: string;
    expected: Money;
    collected: Money;
};

export type CollectionsOverview = {
    month: CollectionsPeriod;
    year: CollectionsPeriod;
    overdue_total: Money;
    overdue_leases: number;
    overdue: {
        lease_id: number;
        tenant_name: string;
        unit_label: string;
        property_name: string;
        outstanding: Money;
        days_late: number;
    }[];
};
