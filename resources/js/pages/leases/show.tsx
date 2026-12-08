import { Head, Link, usePage } from '@inertiajs/react';
import AccountSummary from '@/components/billing/account-summary';
import ChargeTemplates from '@/components/billing/charge-templates';
import InvoiceList from '@/components/billing/invoice-list';
import LateFeeSettings from '@/components/billing/late-fee-settings';
import OneOffChargeDialog from '@/components/billing/one-off-charge-dialog';
import PaymentList from '@/components/billing/payment-list';
import RecordPaymentDialog from '@/components/billing/record-payment-dialog';
import ConfirmAction from '@/components/confirm-action';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatMoney } from '@/lib/money';
import { waive } from '@/routes/invoice-lines';
import { markVoid } from '@/routes/invoices';
import { cancel } from '@/routes/leases';
import { proof, reverse } from '@/routes/payments';
import { index as tenantsIndex, show as tenantShow } from '@/routes/tenants';
import type {
    ChargeTemplateRow,
    InvoiceRow,
    LeaseAccount,
    LeaseDetail,
    Option,
    PaymentRow,
} from '@/types';

type Props = {
    lease: LeaseDetail;
    account: LeaseAccount | null;
    invoices: InvoiceRow[];
    payments: PaymentRow[] | null;
    templates: ChargeTemplateRow[];
    late_fee_types: Option[];
    today: string;
    can: {
        manage_charges: boolean;
        record_payment: boolean;
        view_payments: boolean;
        cancel: boolean;
        manage_late_fee: boolean;
    };
};

export default function LeasesShow({
    lease,
    account,
    invoices,
    payments,
    templates,
    late_fee_types,
    today,
    can,
}: Props) {
    const { errors } = usePage().props;
    const title = `${lease.property_name} · ${lease.unit_label}`;

    return (
        <>
            <Head title={title} />
            <div className="space-y-8 p-4">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div className="space-y-2">
                        <Heading
                            title={title}
                            description={`${lease.starts_on} to ${lease.ends_on} · ${formatMoney(lease.rent)} ${lease.period_label.toLowerCase()}`}
                        />
                        <div className="flex items-center gap-2 text-sm">
                            <Badge variant="outline">
                                {lease.status_label}
                            </Badge>
                            <Link
                                href={tenantShow(lease.tenant.id)}
                                className="hover:underline"
                            >
                                {lease.tenant.name}
                            </Link>
                        </div>
                        {lease.cancelled ? (
                            <p className="text-sm text-muted-foreground">
                                Cancelled.
                            </p>
                        ) : (
                            lease.terminated_on && (
                                <p className="text-sm text-muted-foreground">
                                    Last day {lease.terminated_on}.
                                </p>
                            )
                        )}
                        {lease.billing_starts_on !== lease.starts_on && (
                            <p className="text-sm text-muted-foreground">
                                Billing starts with the period from{' '}
                                {lease.billing_starts_on}.
                            </p>
                        )}
                        <InputError message={errors.lease} />
                    </div>
                    <div className="flex gap-2">
                        {can.manage_charges && (
                            <OneOffChargeDialog
                                leaseId={lease.id}
                                today={today}
                            />
                        )}
                        {can.record_payment && (
                            <RecordPaymentDialog
                                leaseId={lease.id}
                                today={today}
                            />
                        )}
                        {can.cancel && (
                            <ConfirmAction
                                form={cancel.form(lease.id)}
                                triggerLabel="Cancel lease"
                                variant="outline"
                                title="Cancel this lease?"
                                description="Use this for a lease created by mistake. Its unpaid invoices are voided and the unit is free for a corrected lease with the same dates. This cannot be undone."
                                confirmLabel="Cancel lease"
                                testId="cancel-lease"
                            />
                        )}
                    </div>
                </div>

                {account && <AccountSummary account={account} />}

                <section className="space-y-4">
                    <h2 className="text-lg font-semibold">Invoices</h2>
                    <InputError message={errors.invoice} />
                    <InvoiceList
                        invoices={invoices}
                        renderLineActions={(line) =>
                            line.can_waive ? (
                                <ConfirmAction
                                    form={waive.form(line.id)}
                                    triggerLabel="Waive"
                                    triggerSize="sm"
                                    variant="outline"
                                    confirmVariant="default"
                                    title="Waive this late fee?"
                                    description={`Removes the ${formatMoney(line.amount)} ${line.name.toLowerCase()} from the invoice. It is not added again.`}
                                    confirmLabel="Waive late fee"
                                    testId={`waive-line-${line.id}`}
                                />
                            ) : null
                        }
                        renderActions={(invoice) =>
                            invoice.can_void ? (
                                <ConfirmAction
                                    form={markVoid.form(invoice.id)}
                                    triggerLabel="Void"
                                    triggerSize="sm"
                                    variant="outline"
                                    title="Void this invoice?"
                                    description={`Cancels the ${formatMoney(invoice.total)} invoice due ${invoice.due_on}. This cannot be undone and the period is not billed again.`}
                                    confirmLabel="Void invoice"
                                    testId={`void-invoice-${invoice.id}`}
                                />
                            ) : null
                        }
                    />
                </section>

                {payments !== null && (
                    <section className="space-y-4">
                        <h2 className="text-lg font-semibold">Payments</h2>
                        <InputError message={errors.reason ?? errors.payment} />
                        <PaymentList
                            payments={payments}
                            renderActions={(payment) => (
                                <div className="flex justify-end gap-2">
                                    {payment.has_proof && (
                                        <Button
                                            variant="link"
                                            size="sm"
                                            asChild
                                        >
                                            <a href={proof.url(payment.id)}>
                                                Proof
                                            </a>
                                        </Button>
                                    )}
                                    {payment.can_reverse && (
                                        <ConfirmAction
                                            form={reverse.form(payment.id)}
                                            triggerLabel="Reverse"
                                            triggerSize="sm"
                                            variant="outline"
                                            title="Reverse this payment?"
                                            description={`Removes the ${formatMoney(payment.amount)} payment of ${payment.paid_on} from this lease. Use this for mistakes or bounced transfers.`}
                                            confirmLabel="Reverse payment"
                                            testId={`reverse-payment-${payment.id}`}
                                        >
                                            <div className="grid gap-2 py-2">
                                                <Label
                                                    htmlFor={`reason-${payment.id}`}
                                                >
                                                    Reason
                                                </Label>
                                                <Input
                                                    id={`reason-${payment.id}`}
                                                    name="reason"
                                                    maxLength={500}
                                                    required
                                                />
                                            </div>
                                        </ConfirmAction>
                                    )}
                                </div>
                            )}
                        />
                    </section>
                )}

                <LateFeeSettings
                    leaseId={lease.id}
                    lateFee={lease.late_fee}
                    types={late_fee_types}
                    canManage={can.manage_late_fee}
                />

                <ChargeTemplates
                    leaseId={lease.id}
                    templates={templates}
                    canManage={can.manage_charges}
                />
            </div>
        </>
    );
}

LeasesShow.layout = {
    breadcrumbs: [{ title: 'Tenants', href: tenantsIndex() }],
};
