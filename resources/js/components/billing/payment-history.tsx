import { Link } from '@inertiajs/react';
import { Badge } from '@/components/ui/badge';
import { formatMoney } from '@/lib/money';
import { show as showLease } from '@/routes/leases';
import type { PaymentEventRow, PaymentHistory as History } from '@/types';

const kindVariant: Record<
    PaymentEventRow['kind'],
    'default' | 'secondary' | 'destructive' | 'outline'
> = {
    on_time: 'default',
    late: 'secondary',
    partial: 'outline',
    overdue: 'destructive',
};

export default function PaymentHistory({ history }: { history: History }) {
    return (
        <section className="space-y-3">
            <h2 className="text-lg font-semibold">Payment history</h2>
            <p className="text-sm text-muted-foreground">
                {history.on_time} paid on time · {history.late} paid late
                {history.average_days_late !== null &&
                    ` · ${history.average_days_late} days late on average`}
            </p>
            {history.events.length === 0 ? (
                <p className="text-sm text-muted-foreground">
                    No payments yet.
                </p>
            ) : (
                <ul className="divide-y rounded-md border text-sm">
                    {history.events.map((event) => (
                        <li
                            key={event.id}
                            className="flex flex-wrap items-center justify-between gap-2 p-3"
                        >
                            <div className="flex items-center gap-2">
                                <Badge variant={kindVariant[event.kind]}>
                                    {event.kind_label}
                                </Badge>
                                <Link
                                    href={showLease(event.lease_id)}
                                    className="text-muted-foreground hover:underline"
                                >
                                    {event.property_name} · {event.unit_label}
                                </Link>
                            </div>
                            <div className="flex items-center gap-3 tabular-nums">
                                <span>{formatMoney(event.amount)}</span>
                                {event.days_late > 0 && (
                                    <span className="text-muted-foreground">
                                        {event.days_late}{' '}
                                        {event.days_late === 1 ? 'day' : 'days'}{' '}
                                        late
                                    </span>
                                )}
                                <span className="text-muted-foreground">
                                    {event.occurred_on}
                                </span>
                            </div>
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}
