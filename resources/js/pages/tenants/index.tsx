import { Head, Link } from '@inertiajs/react';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { create, index, show } from '@/routes/tenants';
import type { TenantSummary } from '@/types';

type Props = { tenants: TenantSummary[]; can: { create: boolean } };

export default function TenantsIndex({ tenants, can }: Props) {
    return (
        <>
            <Head title="Tenants" />
            <div className="space-y-6 p-4">
                <div className="flex items-start justify-between gap-4">
                    <Heading
                        title="Tenants"
                        description="Everyone renting from you, with or without the app"
                    />
                    {can.create && (
                        <Button asChild>
                            <Link href={create()}>Add tenant</Link>
                        </Button>
                    )}
                </div>

                {tenants.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        No tenants yet.
                    </p>
                ) : (
                    <table className="w-full text-left text-sm">
                        <thead className="border-b text-muted-foreground">
                            <tr>
                                <th className="py-2 font-medium">Name</th>
                                <th className="py-2 font-medium">Phone</th>
                                <th className="py-2 font-medium">App</th>
                            </tr>
                        </thead>
                        <tbody>
                            {tenants.map((tenant) => (
                                <tr key={tenant.id} className="border-b">
                                    <td className="py-2">
                                        <Link
                                            href={show(tenant.id)}
                                            className="font-medium hover:underline"
                                        >
                                            {tenant.name}
                                        </Link>
                                    </td>
                                    <td className="py-2">{tenant.phone}</td>
                                    <td className="py-2">
                                        {tenant.has_account ? (
                                            <Badge>On Ibudo</Badge>
                                        ) : (
                                            <Badge variant="outline">
                                                Offline
                                            </Badge>
                                        )}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                )}
            </div>
        </>
    );
}

TenantsIndex.layout = {
    breadcrumbs: [{ title: 'Tenants', href: index() }],
};
