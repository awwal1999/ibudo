import { Head, Link } from '@inertiajs/react';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { formatMoney } from '@/lib/money';
import { homes as homesRoute } from '@/routes/tenant';
import { show as showLease } from '@/routes/tenant/leases';
import type { Home } from '@/types';

const statusVariant = {
    active: 'default',
    upcoming: 'secondary',
    ended: 'outline',
} as const;

export default function MyHomes({ homes }: { homes: Home[] }) {
    return (
        <>
            <Head title="My homes" />
            <div className="space-y-6 p-4">
                <Heading
                    title="My homes"
                    description="Your tenancies on Ibudo"
                />
                {homes.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        No tenancies are linked to your account yet.
                    </p>
                ) : (
                    <div className="grid gap-4 md:grid-cols-2">
                        {homes.map((home) => (
                            <Card key={home.lease_id}>
                                <CardHeader className="pb-2">
                                    <CardTitle className="flex items-center justify-between gap-2 text-base">
                                        <span>
                                            {home.property_name} ·{' '}
                                            {home.unit_label}
                                        </span>
                                        <Badge
                                            variant={statusVariant[home.status]}
                                        >
                                            {home.status_label}
                                        </Badge>
                                    </CardTitle>
                                </CardHeader>
                                <CardContent className="space-y-1 text-sm">
                                    <p className="text-muted-foreground">
                                        {home.property_address}
                                    </p>
                                    <p>Landlord: {home.landlord_name}</p>
                                    <p>
                                        {home.cancelled
                                            ? 'Cancelled by your landlord'
                                            : `${home.starts_on} to ${home.ends_on}`}
                                    </p>
                                    <p>
                                        {formatMoney(home.rent)} ·{' '}
                                        {home.period_label}
                                    </p>
                                    <Link
                                        href={showLease(home.lease_id)}
                                        className="inline-block pt-2 font-medium hover:underline"
                                    >
                                        Invoices and payments
                                    </Link>
                                </CardContent>
                            </Card>
                        ))}
                    </div>
                )}
            </div>
        </>
    );
}

MyHomes.layout = {
    breadcrumbs: [{ title: 'My homes', href: homesRoute() }],
};
