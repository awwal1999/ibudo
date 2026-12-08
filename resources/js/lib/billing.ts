import { formatMoney } from '@/lib/money';
import type { InvoiceStatus, LateFeeSettings, PaymentStatus } from '@/types';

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

/** One sentence for a lease's late-fee rule, for landlords and tenants. */
export function describeLateFee(fee: LateFeeSettings): string {
    if (fee.type === 'none' || (fee.type === 'flat' && !fee.amount)) {
        return 'No late fee.';
    }

    const amount =
        fee.type === 'flat' && fee.amount
            ? formatMoney(fee.amount)
            : `${fee.percent}% of the unpaid rent and dues`;
    const when =
        fee.grace_days === 0
            ? 'after its due date'
            : `${fee.grace_days} ${fee.grace_days === 1 ? 'day' : 'days'} after its due date`;
    const repeat = fee.recurring
        ? ', and again every rent period it stays unpaid'
        : '';

    return `${amount}, added if a rent invoice is still unpaid ${when}${repeat}.`;
}
