import { Form, Head, Link } from '@inertiajs/react';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { paymentStatusVariant } from '@/lib/billing';
import { formatMoney } from '@/lib/money';
import { show as showLease } from '@/routes/leases';
import { csv, index } from '@/routes/payments';
import type { Option, Paginated, PaymentListRow, SelectOption } from '@/types';

type Filters = {
    property_id: number | null;
    from: string | null;
    to: string | null;
    status: string | null;
};

type Props = {
    payments: Paginated<PaymentListRow>;
    filters: Filters;
    properties: SelectOption[];
    statuses: Option[];
};

const selectClass = 'h-9 rounded-md border bg-transparent px-3 text-sm';

export default function PaymentsIndex({
    payments,
    filters,
    properties,
    statuses,
}: Props) {
    const query = Object.fromEntries(
        Object.entries(filters).filter(
            ([, value]) => value !== null && value !== '',
        ),
    ) as Record<string, string | number>;

    return (
        <>
            <Head title="Payments" />
            <div className="space-y-6 p-4">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <Heading
                        title="Payments"
                        description={`${payments.total} payment${payments.total === 1 ? '' : 's'}`}
                    />
                    <Button variant="outline" asChild>
                        <a href={csv.url({ query })}>Download CSV</a>
                    </Button>
                </div>

                <Form
                    {...index.form()}
                    className="flex flex-wrap items-end gap-3"
                >
                    <div className="grid gap-1">
                        <Label htmlFor="property_id">Property</Label>
                        <select
                            id="property_id"
                            name="property_id"
                            defaultValue={filters.property_id ?? ''}
                            className={selectClass}
                        >
                            <option value="">All properties</option>
                            {properties.map((property) => (
                                <option key={property.id} value={property.id}>
                                    {property.label}
                                </option>
                            ))}
                        </select>
                    </div>
                    <div className="grid gap-1">
                        <Label htmlFor="from">From</Label>
                        <Input
                            id="from"
                            name="from"
                            type="date"
                            defaultValue={filters.from ?? ''}
                        />
                    </div>
                    <div className="grid gap-1">
                        <Label htmlFor="to">To</Label>
                        <Input
                            id="to"
                            name="to"
                            type="date"
                            defaultValue={filters.to ?? ''}
                        />
                    </div>
                    <div className="grid gap-1">
                        <Label htmlFor="status">Status</Label>
                        <select
                            id="status"
                            name="status"
                            defaultValue={filters.status ?? ''}
                            className={selectClass}
                        >
                            <option value="">Any status</option>
                            {statuses.map((status) => (
                                <option key={status.value} value={status.value}>
                                    {status.label}
                                </option>
                            ))}
                        </select>
                    </div>
                    <Button type="submit" variant="secondary">
                        Filter
                    </Button>
                    <Button variant="link" asChild>
                        <Link href={index()}>Clear</Link>
                    </Button>
                </Form>

                {payments.data.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        No payments match.
                    </p>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full text-left text-sm">
                            <thead className="border-b text-muted-foreground">
                                <tr>
                                    <th className="py-2 font-medium">
                                        Paid on
                                    </th>
                                    <th className="py-2 font-medium">Tenant</th>
                                    <th className="py-2 font-medium">Unit</th>
                                    <th className="py-2 text-right font-medium">
                                        Amount
                                    </th>
                                    <th className="py-2 font-medium">Status</th>
                                    <th className="py-2 font-medium">Note</th>
                                </tr>
                            </thead>
                            <tbody>
                                {payments.data.map((payment) => (
                                    <tr key={payment.id} className="border-b">
                                        <td className="py-2">
                                            {payment.paid_on}
                                        </td>
                                        <td className="py-2">
                                            <Link
                                                href={showLease(
                                                    payment.lease_id,
                                                )}
                                                className="hover:underline"
                                            >
                                                {payment.tenant_name}
                                            </Link>
                                        </td>
                                        <td className="py-2">
                                            {payment.property_name} ·{' '}
                                            {payment.unit_label}
                                        </td>
                                        <td className="py-2 text-right">
                                            {formatMoney(payment.amount)}
                                        </td>
                                        <td className="py-2">
                                            <Badge
                                                variant={
                                                    paymentStatusVariant[
                                                        payment.status
                                                    ]
                                                }
                                            >
                                                {payment.status_label}
                                            </Badge>
                                        </td>
                                        <td className="py-2 text-muted-foreground">
                                            {payment.reversal_reason ??
                                                payment.note}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}

                {payments.last_page > 1 && (
                    <div className="flex items-center justify-between text-sm">
                        <span>
                            Page {payments.current_page} of {payments.last_page}
                        </span>
                        <div className="flex gap-2">
                            {payments.prev_page_url && (
                                <Button variant="outline" size="sm" asChild>
                                    <Link href={payments.prev_page_url}>
                                        Previous
                                    </Link>
                                </Button>
                            )}
                            {payments.next_page_url && (
                                <Button variant="outline" size="sm" asChild>
                                    <Link href={payments.next_page_url}>
                                        Next
                                    </Link>
                                </Button>
                            )}
                        </div>
                    </div>
                )}
            </div>
        </>
    );
}

PaymentsIndex.layout = {
    breadcrumbs: [{ title: 'Payments', href: index() }],
};
