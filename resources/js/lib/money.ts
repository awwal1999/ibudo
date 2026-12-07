import type { Money } from '@/types';

export function formatMoney(money: Money): string {
    return new Intl.NumberFormat('en-NG', {
        style: 'currency',
        currency: money.currency,
    }).format(money.amount / 100);
}
