import type { InvoiceStatus, PaymentStatus } from '@/types';

type BadgeVariant = 'default' | 'secondary' | 'destructive' | 'outline';

export const invoiceStatusVariant: Record<InvoiceStatus, BadgeVariant> = {
    open: 'secondary',
    partially_paid: 'secondary',
    paid: 'default',
    overdue: 'destructive',
    void: 'outline',
};

export const paymentStatusVariant: Record<PaymentStatus, BadgeVariant> = {
    succeeded: 'default',
    reversed: 'outline',
};
