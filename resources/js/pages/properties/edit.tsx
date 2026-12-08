import { Form, Head, usePage } from '@inertiajs/react';
import ConfirmAction from '@/components/confirm-action';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { destroy, index, update } from '@/routes/properties';
import type { Option, PropertyDetail } from '@/types';

type Props = {
    property: PropertyDetail;
    types: Option[];
    can: { delete: boolean };
};

export default function PropertiesEdit({ property, types, can }: Props) {
    const { errors } = usePage().props;
    return (
        <>
            <Head title={`Edit ${property.name}`} />
            <div className="max-w-xl space-y-6 p-4">
                <Heading title={`Edit ${property.name}`} />
                <Form {...update.form(property.id)} className="space-y-6">
                    {({ processing, errors }) => (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor="name">Name</Label>
                                <Input
                                    id="name"
                                    name="name"
                                    required
                                    defaultValue={property.name}
                                />
                                <InputError message={errors.name} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="address">Address</Label>
                                <Input
                                    id="address"
                                    name="address"
                                    required
                                    defaultValue={property.address}
                                />
                                <InputError message={errors.address} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="type">Type</Label>
                                <select
                                    id="type"
                                    name="type"
                                    required
                                    defaultValue={property.type}
                                    className="h-9 rounded-md border bg-transparent px-3 text-sm"
                                >
                                    {types.map((type) => (
                                        <option
                                            key={type.value}
                                            value={type.value}
                                        >
                                            {type.label}
                                        </option>
                                    ))}
                                </select>
                                <InputError message={errors.type} />
                            </div>
                            <Button disabled={processing}>Save changes</Button>
                        </>
                    )}
                </Form>

                {can.delete && (
                    <div className="space-y-2 border-t pt-6">
                        <ConfirmAction
                            form={destroy.form(property.id)}
                            triggerLabel="Delete property"
                            title="Delete property?"
                            description={`This permanently deletes ${property.name}. This cannot be undone.`}
                            confirmLabel="Delete property"
                            testId="delete-property"
                        />
                        <InputError message={errors.property} />
                    </div>
                )}
            </div>
        </>
    );
}

PropertiesEdit.layout = {
    breadcrumbs: [{ title: 'Properties', href: index() }],
};
