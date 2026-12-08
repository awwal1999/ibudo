import { Head } from '@inertiajs/react';
import AccountSummary from '@/components/billing/account-summary';
import InvoiceList from '@/components/billing/invoice-list';
import PaymentList from '@/components/billing/payment-list';
import Heading from '@/components/heading';
import { describeLateFee } from '@/lib/billing';
import { formatMoney } from '@/lib/money';
import { homes as homesRoute } from '@/routes/tenant';
import type {
    Home,
    InvoiceRow,
    LateFeeSettings,
    LeaseAccount,
    PaymentRow,
} from '@/types';

type Props = {
    home: Home & { late_fee: LateFeeSettings };
    account: LeaseAccount;
    invoices: InvoiceRow[];
    payments: PaymentRow[];
};

export default function TenantLease({
    home,
    account,
    invoices,
    payments,
}: Props) {
    const title = `${home.property_name} · ${home.unit_label}`;

    return (
        <>
            <Head title={title} />
            <div className="space-y-8 p-4">
                <div className="space-y-1">
                    <Heading
                        title={title}
                        description={`${home.landlord_name} · ${formatMoney(home.rent)} ${home.period_label.toLowerCase()}`}
                    />
                    <p className="text-sm text-muted-foreground">
                        {home.cancelled
                            ? 'Cancelled by your landlord.'
                            : `${home.starts_on} to ${home.ends_on}`}
                    </p>
                    {home.late_fee.type !== 'none' && (
                        <p className="text-sm text-muted-foreground">
                            Late fee: {describeLateFee(home.late_fee)}
                        </p>
                    )}
                </div>

                <AccountSummary account={account} viewer="tenant" />

                <section className="space-y-4">
                    <h2 className="text-lg font-semibold">Invoices</h2>
                    <InvoiceList invoices={invoices} />
                </section>

                <section className="space-y-4">
                    <h2 className="text-lg font-semibold">Payments</h2>
                    <p className="text-sm text-muted-foreground">
                        Payments your landlord has recorded.
                    </p>
                    <PaymentList payments={payments} />
                </section>
            </div>
        </>
    );
}

TenantLease.layout = {
    breadcrumbs: [{ title: 'My homes', href: homesRoute() }],
};
