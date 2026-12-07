import { Form, Head, Link } from '@inertiajs/react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatMoney } from '@/lib/money';
import { create as createLease, end } from '@/routes/leases';
import { edit, index } from '@/routes/tenants';
import type { LeaseRow, TenantDetail } from '@/types';

type Props = { tenant: TenantDetail; leases: LeaseRow[] };

const statusVariant = {
    active: 'default',
    upcoming: 'secondary',
    ended: 'outline',
} as const;

export default function TenantsShow({ tenant, leases }: Props) {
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
                        <Button asChild>
                            <Link
                                href={createLease({
                                    query: { tenant_id: tenant.id },
                                })}
                            >
                                New lease
                            </Link>
                        </Button>
                        <Button variant="outline" asChild>
                            <Link href={edit(tenant.id)}>Edit</Link>
                        </Button>
                    </div>
                </div>

                <section className="space-y-4">
                    <h2 className="text-lg font-semibold">Leases</h2>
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
                                            <div className="font-medium">
                                                {lease.unit_label}
                                            </div>
                                            <div className="text-muted-foreground">
                                                {lease.property_name}
                                            </div>
                                        </td>
                                        <td className="py-2">
                                            {lease.starts_on} to {lease.ends_on}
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
                                                {lease.status}
                                            </Badge>
                                        </td>
                                        <td className="py-2 text-right">
                                            {lease.can_end && (
                                                <Form {...end.form(lease.id)}>
                                                    {({
                                                        processing,
                                                        errors,
                                                    }) => (
                                                        <>
                                                            <Button
                                                                size="sm"
                                                                variant="outline"
                                                                disabled={
                                                                    processing
                                                                }
                                                            >
                                                                End lease
                                                            </Button>
                                                            <InputError
                                                                message={
                                                                    errors.lease
                                                                }
                                                            />
                                                        </>
                                                    )}
                                                </Form>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    )}
                </section>
            </div>
        </>
    );
}

TenantsShow.layout = {
    breadcrumbs: [{ title: 'Tenants', href: index() }],
};
