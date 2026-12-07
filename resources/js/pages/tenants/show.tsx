import { Head, Link } from '@inertiajs/react';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { edit, index } from '@/routes/tenants';
import type { TenantDetail } from '@/types';

type Props = { tenant: TenantDetail };

export default function TenantsShow({ tenant }: Props) {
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
                    <Button variant="outline" asChild>
                        <Link href={edit(tenant.id)}>Edit</Link>
                    </Button>
                </div>
            </div>
        </>
    );
}

TenantsShow.layout = {
    breadcrumbs: [{ title: 'Tenants', href: index() }],
};
