import { Form, Head, Link } from '@inertiajs/react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { index, show } from '@/routes/properties';
import { destroy, update } from '@/routes/units';

type Props = {
    unit: { id: number; label: string };
    property: { id: number; name: string };
};

export default function UnitsEdit({ unit, property }: Props) {
    return (
        <>
            <Head title={`Edit ${unit.label}`} />
            <div className="max-w-xl space-y-6 p-4">
                <Heading
                    title={`Edit ${unit.label}`}
                    description={property.name}
                />
                <Form {...update.form(unit.id)} className="space-y-6">
                    {({ processing, errors }) => (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor="label">Label</Label>
                                <Input
                                    id="label"
                                    name="label"
                                    required
                                    defaultValue={unit.label}
                                />
                                <InputError message={errors.label} />
                            </div>
                            <div className="flex items-center gap-4">
                                <Button disabled={processing}>Save</Button>
                                <Link
                                    href={show(property.id)}
                                    className="text-sm hover:underline"
                                >
                                    Cancel
                                </Link>
                            </div>
                        </>
                    )}
                </Form>
                <Form {...destroy.form(unit.id)} className="border-t pt-6">
                    {({ processing, errors }) => (
                        <div className="space-y-2">
                            <Button variant="destructive" disabled={processing}>
                                Delete unit
                            </Button>
                            <InputError message={errors.unit} />
                        </div>
                    )}
                </Form>
            </div>
        </>
    );
}

UnitsEdit.layout = {
    breadcrumbs: [{ title: 'Properties', href: index() }],
};
