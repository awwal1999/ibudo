import { Form, Head, Link } from '@inertiajs/react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { create as createLease, show as showLease } from '@/routes/leases';
import { edit, index } from '@/routes/properties';
import { store as storeUnit } from '@/routes/properties/units';
import { edit as editUnit } from '@/routes/units';
import type { PropertyDetail, UnitRow } from '@/types';

type Props = {
    property: PropertyDetail;
    units: UnitRow[];
    can: { update: boolean; manage_units: boolean; create_lease: boolean };
};

export default function PropertiesShow({ property, units, can }: Props) {
    return (
        <>
            <Head title={property.name} />
            <div className="space-y-6 p-4">
                <div className="flex items-start justify-between gap-4">
                    <Heading
                        title={property.name}
                        description={`${property.type_label} · ${property.address}`}
                    />
                    {can.update && (
                        <Button variant="outline" asChild>
                            <Link href={edit(property.id)}>Edit</Link>
                        </Button>
                    )}
                </div>

                <section className="space-y-4">
                    <h2 className="text-lg font-semibold">Units</h2>
                    {units.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            No units yet.
                        </p>
                    ) : (
                        <table className="w-full text-left text-sm">
                            <thead className="border-b text-muted-foreground">
                                <tr>
                                    <th className="py-2 font-medium">Unit</th>
                                    <th className="py-2 font-medium">
                                        Occupancy
                                    </th>
                                    <th className="py-2 font-medium" />
                                </tr>
                            </thead>
                            <tbody>
                                {units.map((unit) => (
                                    <tr key={unit.id} className="border-b">
                                        <td className="py-2 font-medium">
                                            {unit.label}
                                        </td>
                                        <td className="py-2">
                                            {unit.occupied ? (
                                                unit.lease_id ? (
                                                    <Link
                                                        href={showLease(
                                                            unit.lease_id,
                                                        )}
                                                    >
                                                        <Badge>
                                                            {unit.tenant_name ??
                                                                'Occupied'}
                                                        </Badge>
                                                    </Link>
                                                ) : (
                                                    <Badge>
                                                        {unit.tenant_name ??
                                                            'Occupied'}
                                                    </Badge>
                                                )
                                            ) : can.create_lease ? (
                                                <Link
                                                    href={createLease({
                                                        query: {
                                                            unit_id: unit.id,
                                                        },
                                                    })}
                                                    className="text-sm hover:underline"
                                                >
                                                    Vacant · add lease
                                                </Link>
                                            ) : (
                                                <span className="text-sm text-muted-foreground">
                                                    Vacant
                                                </span>
                                            )}
                                        </td>
                                        <td className="py-2 text-right">
                                            {can.manage_units && (
                                                <Link
                                                    href={editUnit(unit.id)}
                                                    className="text-sm hover:underline"
                                                >
                                                    Edit
                                                </Link>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    )}

                    {can.manage_units && (
                        <Form
                            {...storeUnit.form(property.id)}
                            resetOnSuccess
                            className="flex max-w-md items-start gap-2"
                        >
                            {({ processing, errors }) => (
                                <>
                                    <div className="flex-1 space-y-1">
                                        <Input
                                            name="label"
                                            required
                                            placeholder="Flat 2B"
                                            aria-label="Unit label"
                                        />
                                        <InputError message={errors.label} />
                                    </div>
                                    <Button disabled={processing}>
                                        Add unit
                                    </Button>
                                </>
                            )}
                        </Form>
                    )}
                </section>
            </div>
        </>
    );
}

PropertiesShow.layout = {
    breadcrumbs: [{ title: 'Properties', href: index() }],
};
