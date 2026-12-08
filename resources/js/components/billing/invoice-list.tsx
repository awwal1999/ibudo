import type { ReactNode } from 'react';
import { Badge } from '@/components/ui/badge';
import { invoiceStatusVariant } from '@/lib/billing';
import { formatMoney } from '@/lib/money';
import type { InvoiceLineRow, InvoiceRow } from '@/types';

type Props = {
    invoices: InvoiceRow[];
    renderActions?: (invoice: InvoiceRow) => ReactNode;
    renderLineActions?: (line: InvoiceLineRow) => ReactNode;
};

export default function InvoiceList({
    invoices,
    renderActions,
    renderLineActions,
}: Props) {
    if (invoices.length === 0) {
        return (
            <p className="text-sm text-muted-foreground">No invoices yet.</p>
        );
    }

    return (
        <div className="overflow-x-auto">
            <table className="w-full text-left text-sm">
                <thead className="border-b text-muted-foreground">
                    <tr>
                        <th className="py-2 font-medium">Due</th>
                        <th className="py-2 font-medium">For</th>
                        <th className="py-2 text-right font-medium">Total</th>
                        <th className="py-2 text-right font-medium">Paid</th>
                        <th className="py-2 font-medium">Status</th>
                        {renderActions && <th className="py-2 font-medium" />}
                    </tr>
                </thead>
                <tbody>
                    {invoices.map((invoice) => (
                        <tr
                            key={invoice.id}
                            className="border-b align-top"
                            data-test={`invoice-${invoice.id}`}
                        >
                            <td className="py-2">{invoice.due_on}</td>
                            <td className="py-2">
                                {invoice.period_start && (
                                    <div className="font-medium">
                                        {invoice.period_start} to{' '}
                                        {invoice.period_end}
                                    </div>
                                )}
                                <ul className="space-y-1 text-muted-foreground">
                                    {invoice.lines.map((line) => (
                                        <li
                                            key={line.id}
                                            className="flex flex-wrap items-center gap-2"
                                            data-test={`line-${line.id}`}
                                        >
                                            <span
                                                className={
                                                    line.waived
                                                        ? 'line-through'
                                                        : undefined
                                                }
                                            >
                                                {line.name}:{' '}
                                                {formatMoney(line.amount)}
                                            </span>
                                            {line.waived && (
                                                <Badge variant="outline">
                                                    Waived
                                                </Badge>
                                            )}
                                            {renderLineActions?.(line)}
                                        </li>
                                    ))}
                                </ul>
                            </td>
                            <td className="py-2 text-right">
                                {formatMoney(invoice.total)}
                            </td>
                            <td className="py-2 text-right">
                                {formatMoney(invoice.paid_amount)}
                            </td>
                            <td className="py-2">
                                <Badge
                                    variant={
                                        invoiceStatusVariant[invoice.status]
                                    }
                                >
                                    {invoice.status_label}
                                </Badge>
                            </td>
                            {renderActions && (
                                <td className="py-2 text-right">
                                    {renderActions(invoice)}
                                </td>
                            )}
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}
