import { Form, Head, Link, usePage } from '@inertiajs/react';
import ConfirmAction from '@/components/confirm-action';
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
    can: { delete: boolean };
};

export default function UnitsEdit({ unit, property, can }: Props) {
    const { errors } = usePage().props;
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
                {can.delete && (
                    <div className="space-y-2 border-t pt-6">
                        <ConfirmAction
                            form={destroy.form(unit.id)}
                            triggerLabel="Delete unit"
                            title="Delete unit?"
                            description={`This permanently deletes unit ${unit.label}. This cannot be undone.`}
                            confirmLabel="Delete unit"
                            testId="delete-unit"
                        />
                        <InputError message={errors.unit} />
                    </div>
                )}
            </div>
        </>
    );
}

UnitsEdit.layout = {
    breadcrumbs: [{ title: 'Properties', href: index() }],
};
