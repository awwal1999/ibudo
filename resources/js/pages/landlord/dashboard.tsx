import { Head, Link, usePage } from '@inertiajs/react';
import Heading from '@/components/heading';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { dashboard } from '@/routes';
import { index as propertiesIndex } from '@/routes/properties';
import { show as showTenant } from '@/routes/tenants';

type Overview = {
    properties: number;
    units: number;
    occupied_units: number;
    vacant_units: number;
    tenants: number;
    offline_tenants: number;
    active_leases: number;
    can_view_tenants: boolean;
    ending_soon: {
        lease_id: number;
        tenant_id: number;
        tenant_name: string;
        unit_label: string;
        property_name: string;
        ends_on: string;
    }[];
};

function Stat({
    label,
    value,
    hint,
}: {
    label: string;
    value: number;
    hint?: string;
}) {
    return (
        <Card>
            <CardHeader className="pb-2">
                <CardTitle className="text-sm font-medium text-muted-foreground">
                    {label}
                </CardTitle>
            </CardHeader>
            <CardContent>
                <div className="text-3xl font-semibold tabular-nums">
                    {value}
                </div>
                {hint && (
                    <p className="mt-1 text-xs text-muted-foreground">{hint}</p>
                )}
            </CardContent>
        </Card>
    );
}

export default function LandlordDashboard({
    overview,
}: {
    overview: Overview;
}) {
    const isManager = usePage().props.auth.activeRole === 'manager';

    return (
        <>
            <Head title="Dashboard" />
            <div className="space-y-6 p-4">
                <Heading title="Overview" />

                {overview.properties === 0 && isManager ? (
                    <p className="text-sm text-muted-foreground">
                        No properties assigned to you yet.
                    </p>
                ) : overview.properties === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        No properties yet.{' '}
                        <Link href={propertiesIndex()} className="underline">
                            Go to properties
                        </Link>
                        .
                    </p>
                ) : (
                    <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        <Stat label="Properties" value={overview.properties} />
                        <Stat
                            label="Units"
                            value={overview.units}
                            hint={`${overview.vacant_units} vacant`}
                        />
                        <Stat
                            label="Occupied"
                            value={overview.occupied_units}
                            hint={`${overview.active_leases} active leases`}
                        />
                        {overview.can_view_tenants && (
                            <Stat
                                label="Tenants"
                                value={overview.tenants}
                                hint={`${overview.offline_tenants} offline`}
                            />
                        )}
                    </div>
                )}

                {overview.can_view_tenants && (
                    <section className="space-y-2">
                        <h2 className="text-lg font-semibold">
                            Leases ending in the next 60 days
                        </h2>
                        {overview.ending_soon.length === 0 ? (
                            <p className="text-sm text-muted-foreground">
                                None.
                            </p>
                        ) : (
                            <ul className="divide-y rounded-md border text-sm">
                                {overview.ending_soon.map((lease) => (
                                    <li
                                        key={lease.lease_id}
                                        className="flex items-center justify-between p-3"
                                    >
                                        <div>
                                            <Link
                                                href={showTenant(
                                                    lease.tenant_id,
                                                )}
                                                className="font-medium hover:underline"
                                            >
                                                {lease.tenant_name}
                                            </Link>
                                            <div className="text-muted-foreground">
                                                {lease.property_name} ·{' '}
                                                {lease.unit_label}
                                            </div>
                                        </div>
                                        <div className="tabular-nums">
                                            {lease.ends_on}
                                        </div>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </section>
                )}
            </div>
        </>
    );
}

LandlordDashboard.layout = {
    breadcrumbs: [{ title: 'Dashboard', href: dashboard() }],
};
