import { Form, Head, Link, usePage } from '@inertiajs/react';
import PaymentHistory from '@/components/billing/payment-history';
import ConfirmAction from '@/components/confirm-action';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatMoney } from '@/lib/money';
import { create as createLease, end, show as showLease } from '@/routes/leases';
import { edit, index } from '@/routes/tenants';
import {
    destroy as destroyInvite,
    store as storeInvite,
} from '@/routes/tenants/invite';
import type {
    LeaseRow,
    PaymentHistory as History,
    TenantDetail,
    TenantInvite,
} from '@/types';

type Props = {
    tenant: TenantDetail;
    leases: LeaseRow[];
    invite: TenantInvite | null;
    payment_history: History | null;
    can: { update: boolean; create_lease: boolean; invite: boolean };
};

const statusVariant = {
    active: 'default',
    upcoming: 'secondary',
    ended: 'outline',
} as const;

export default function TenantsShow({
    tenant,
    leases,
    invite,
    payment_history,
    can,
}: Props) {
    const { errors } = usePage().props;

    return (
        <>
            <Head title={tenant.name} />
            <div className="space-y-6 p-4">
                <div className="flex items-start justify-between gap-4">
                    <div className="space-y-2">
                        <Heading
                            title={tenant.name}
                            description={[tenant.phone, tenant.email]
                                .filter(Boolean)
                                .join(' · ')}
                        />
                        {tenant.has_account ? (
                            <Badge>On Ibudo</Badge>
                        ) : (
                            <Badge variant="outline">Offline</Badge>
                        )}
                    </div>
                    <div className="flex gap-2">
                        {can.create_lease && (
                            <Button asChild>
                                <Link
                                    href={createLease({
                                        query: { tenant_id: tenant.id },
                                    })}
                                >
                                    New lease
                                </Link>
                            </Button>
                        )}
                        {can.update && (
                            <Button variant="outline" asChild>
                                <Link href={edit(tenant.id)}>Edit</Link>
                            </Button>
                        )}
                    </div>
                </div>

                {can.invite && (
                    <section className="space-y-2 rounded-md border p-4">
                        <h2 className="font-semibold">Ibudo account</h2>
                        {invite ? (
                            <>
                                <p className="text-sm text-muted-foreground">
                                    {invite.expired
                                        ? `The invite expired on ${invite.expires_on}.`
                                        : invite.sent_on
                                          ? `Invite sent ${invite.sent_on}, expires ${invite.expires_on}.`
                                          : `Invite expires ${invite.expires_on}.`}
                                </p>
                                <div className="flex gap-2">
                                    <Form {...storeInvite.form(tenant.id)}>
                                        {({ processing }) => (
                                            <Button
                                                size="sm"
                                                variant="outline"
                                                disabled={processing}
                                            >
                                                Send again
                                            </Button>
                                        )}
                                    </Form>
                                    <ConfirmAction
                                        form={destroyInvite.form(tenant.id)}
                                        triggerLabel="Cancel invite"
                                        triggerSize="sm"
                                        title="Cancel this invite?"
                                        description={`The link sent to ${tenant.phone} will stop working.`}
                                        confirmLabel="Cancel invite"
                                        testId="cancel-tenant-invite"
                                    />
                                </div>
                            </>
                        ) : (
                            <>
                                <p className="text-sm text-muted-foreground">
                                    Invite {tenant.name} to see their home on
                                    Ibudo. We will text a link to {tenant.phone}
                                    .
                                </p>
                                <Form {...storeInvite.form(tenant.id)}>
                                    {({ processing }) => (
                                        <Button
                                            size="sm"
                                            disabled={processing}
                                            data-test="invite-tenant"
                                        >
                                            Invite to Ibudo
                                        </Button>
                                    )}
                                </Form>
                            </>
                        )}
                        <InputError message={errors.phone} />
                    </section>
                )}

                {tenant.has_account && (
                    <section className="space-y-2 rounded-md border p-4">
                        <h2 className="font-semibold">Ibudo account</h2>
                        <p className="text-sm text-muted-foreground">
                            Linked to an Ibudo account
                        </p>
                    </section>
                )}

                <section className="space-y-4">
                    <h2 className="text-lg font-semibold">Leases</h2>
                    <InputError
                        message={errors.lease ?? errors.terminated_on}
                    />
                    {leases.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            No leases yet.
                        </p>
                    ) : (
                        <table className="w-full text-left text-sm">
                            <thead className="border-b text-muted-foreground">
                                <tr>
                                    <th className="py-2 font-medium">Unit</th>
                                    <th className="py-2 font-medium">Period</th>
                                    <th className="py-2 font-medium">Rent</th>
                                    <th className="py-2 font-medium">Status</th>
                                    <th className="py-2 font-medium" />
                                </tr>
                            </thead>
                            <tbody>
                                {leases.map((lease) => (
                                    <tr key={lease.id} className="border-b">
                                        <td className="py-2">
                                            <Link
                                                href={showLease(lease.id)}
                                                className="font-medium hover:underline"
                                            >
                                                {lease.unit_label}
                                            </Link>
                                            <div className="text-muted-foreground">
                                                {lease.property_name}
                                            </div>
                                        </td>
                                        <td className="py-2">
                                            {lease.starts_on} to {lease.ends_on}
                                            {lease.cancelled ? (
                                                <div className="text-muted-foreground">
                                                    Cancelled
                                                </div>
                                            ) : (
                                                lease.terminated_on && (
                                                    <div className="text-muted-foreground">
                                                        Last day{' '}
                                                        {lease.terminated_on}
                                                    </div>
                                                )
                                            )}
                                        </td>
                                        <td className="py-2">
                                            {formatMoney(lease.rent)}
                                            <div className="text-muted-foreground">
                                                {lease.period_label}
                                            </div>
                                        </td>
                                        <td className="py-2">
                                            <Badge
                                                variant={
                                                    statusVariant[lease.status]
                                                }
                                            >
                                                {lease.status_label}
                                            </Badge>
                                        </td>
                                        <td className="py-2 text-right">
                                            {lease.can_end &&
                                                lease.can_manage && (
                                                    <ConfirmAction
                                                        form={end.form(
                                                            lease.id,
                                                        )}
                                                        triggerLabel="End lease"
                                                        triggerSize="sm"
                                                        variant="outline"
                                                        title="End this lease?"
                                                        description={`Ends ${tenant.name}'s lease on ${lease.unit_label} (${lease.property_name}). No new invoices for periods starting after the last day. Invoices already issued stay; void them on the lease page if needed.`}
                                                        confirmLabel="End lease"
                                                        testId={`end-lease-${lease.id}`}
                                                    >
                                                        <div className="grid gap-2 py-2">
                                                            <Label
                                                                htmlFor={`terminated_on-${lease.id}`}
                                                            >
                                                                Tenant's last
                                                                day
                                                            </Label>
                                                            <Input
                                                                id={`terminated_on-${lease.id}`}
                                                                name="terminated_on"
                                                                type="date"
                                                                required
                                                                defaultValue={
                                                                    lease.default_last_day
                                                                }
                                                                min={
                                                                    lease.starts_on
                                                                }
                                                                max={
                                                                    lease.ends_on
                                                                }
                                                            />
                                                        </div>
                                                    </ConfirmAction>
                                                )}
                                            {lease.can_change_last_day &&
                                                lease.can_manage && (
                                                    <div className="flex justify-end gap-2">
                                                        <ConfirmAction
                                                            form={end.form(
                                                                lease.id,
                                                            )}
                                                            triggerLabel="Change last day"
                                                            triggerSize="sm"
                                                            variant="outline"
                                                            confirmVariant="default"
                                                            title="Change the last day?"
                                                            description="No new invoices for periods starting after the last day. Invoices already issued stay; void them on the lease page if needed."
                                                            confirmLabel="Save last day"
                                                            testId={`change-last-day-${lease.id}`}
                                                        >
                                                            <div className="grid gap-2 py-2">
                                                                <Label
                                                                    htmlFor={`new_terminated_on-${lease.id}`}
                                                                >
                                                                    Tenant's
                                                                    last day
                                                                </Label>
                                                                <Input
                                                                    id={`new_terminated_on-${lease.id}`}
                                                                    name="terminated_on"
                                                                    type="date"
                                                                    required
                                                                    defaultValue={
                                                                        lease.default_last_day
                                                                    }
                                                                    min={
                                                                        lease.min_last_day
                                                                    }
                                                                    max={
                                                                        lease.ends_on
                                                                    }
                                                                />
                                                            </div>
                                                        </ConfirmAction>
                                                        <ConfirmAction
                                                            form={end.form(
                                                                lease.id,
                                                            )}
                                                            triggerLabel="Undo end"
                                                            triggerSize="sm"
                                                            variant="outline"
                                                            confirmVariant="default"
                                                            title="Undo the end of this lease?"
                                                            description={`The lease runs to ${lease.ends_on} again and periods up to then are billed as usual.`}
                                                            confirmLabel="Undo end"
                                                            testId={`undo-end-${lease.id}`}
                                                        >
                                                            <input
                                                                type="hidden"
                                                                name="undo"
                                                                value="1"
                                                            />
                                                        </ConfirmAction>
                                                    </div>
                                                )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    )}
                </section>

                {payment_history && (
                    <PaymentHistory history={payment_history} />
                )}
            </div>
        </>
    );
}

TenantsShow.layout = {
    breadcrumbs: [{ title: 'Tenants', href: index() }],
};
