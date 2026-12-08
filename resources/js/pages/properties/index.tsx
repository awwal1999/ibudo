import { Head, Link } from '@inertiajs/react';
import Heading from '@/components/heading';
import { Button } from '@/components/ui/button';
import { create, index, show } from '@/routes/properties';
import type { PropertySummary } from '@/types';

type Props = { properties: PropertySummary[]; can: { create: boolean } };

export default function PropertiesIndex({ properties, can }: Props) {
    return (
        <>
            <Head title="Properties" />
            <div className="space-y-6 p-4">
                <div className="flex items-start justify-between gap-4">
                    <Heading
                        title="Properties"
                        description="Buildings and houses you rent out"
                    />
                    {can.create && (
                        <Button asChild>
                            <Link href={create()}>Add property</Link>
                        </Button>
                    )}
                </div>

                {properties.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        {can.create
                            ? 'No properties yet. Add your first property to start adding units and tenants.'
                            : 'No properties to show yet.'}
                    </p>
                ) : (
                    <table className="w-full text-left text-sm">
                        <thead className="border-b text-muted-foreground">
                            <tr>
                                <th className="py-2 font-medium">Name</th>
                                <th className="py-2 font-medium">Type</th>
                                <th className="py-2 font-medium">Units</th>
                            </tr>
                        </thead>
                        <tbody>
                            {properties.map((property) => (
                                <tr key={property.id} className="border-b">
                                    <td className="py-2">
                                        <Link
                                            href={show(property.id)}
                                            className="font-medium hover:underline"
                                        >
                                            {property.name}
                                        </Link>
                                        <div className="text-muted-foreground">
                                            {property.address}
                                        </div>
                                    </td>
                                    <td className="py-2">
                                        {property.type_label}
                                    </td>
                                    <td className="py-2">
                                        {property.units_count}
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

PropertiesIndex.layout = {
    breadcrumbs: [{ title: 'Properties', href: index() }],
};
