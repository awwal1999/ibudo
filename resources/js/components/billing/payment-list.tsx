import type { ReactNode } from 'react';
import { Badge } from '@/components/ui/badge';
import { paymentStatusVariant } from '@/lib/billing';
import { formatMoney } from '@/lib/money';
import type { PaymentRow } from '@/types';

type Props = {
    payments: PaymentRow[];
    renderActions?: (payment: PaymentRow) => ReactNode;
};

export default function PaymentList({ payments, renderActions }: Props) {
    if (payments.length === 0) {
        return (
            <p className="text-sm text-muted-foreground">No payments yet.</p>
        );
    }

    return (
        <div className="overflow-x-auto">
            <table className="w-full text-left text-sm">
                <thead className="border-b text-muted-foreground">
                    <tr>
                        <th className="py-2 font-medium">Paid on</th>
                        <th className="py-2 text-right font-medium">Amount</th>
                        <th className="py-2 font-medium">Status</th>
                        <th className="py-2 font-medium">Details</th>
                        {renderActions && <th className="py-2 font-medium" />}
                    </tr>
                </thead>
                <tbody>
                    {payments.map((payment) => (
                        <tr
                            key={payment.id}
                            className="border-b align-top"
                            data-test={`payment-${payment.id}`}
                        >
                            <td className="py-2">{payment.paid_on}</td>
                            <td className="py-2 text-right">
                                {formatMoney(payment.amount)}
                            </td>
                            <td className="py-2">
                                <Badge
                                    variant={
                                        paymentStatusVariant[payment.status]
                                    }
                                >
                                    {payment.status_label}
                                </Badge>
                            </td>
                            <td className="py-2 text-muted-foreground">
                                <div>{payment.method_label}</div>
                                {payment.note && <div>{payment.note}</div>}
                                {payment.recorded_by && (
                                    <div>By {payment.recorded_by}</div>
                                )}
                                {payment.reversal_reason && (
                                    <div>
                                        Reversed: {payment.reversal_reason}
                                    </div>
                                )}
                            </td>
                            {renderActions && (
                                <td className="py-2 text-right">
                                    {renderActions(payment)}
                                </td>
                            )}
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}
