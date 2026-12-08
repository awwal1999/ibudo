import { Form, Head } from '@inertiajs/react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { create, index, store } from '@/routes/properties';
import type { Option } from '@/types';

type Props = { types: Option[] };

export default function PropertiesCreate({ types }: Props) {
    return (
        <>
            <Head title="Add property" />
            <div className="max-w-xl space-y-6 p-4">
                <Heading title="Add property" />
                <Form {...store.form()} className="space-y-6">
                    {({ processing, errors }) => (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor="name">Name</Label>
                                <Input
                                    id="name"
                                    name="name"
                                    required
                                    placeholder="Palm Court"
                                />
                                <InputError message={errors.name} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="address">Address</Label>
                                <Input
                                    id="address"
                                    name="address"
                                    required
                                    placeholder="12 Admiralty Way, Lekki"
                                />
                                <InputError message={errors.address} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="type">Type</Label>
                                <select
                                    id="type"
                                    name="type"
                                    required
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
                            <Button disabled={processing}>Save property</Button>
                        </>
                    )}
                </Form>
            </div>
        </>
    );
}

PropertiesCreate.layout = {
    breadcrumbs: [
        { title: 'Properties', href: index() },
        { title: 'Add property', href: create() },
    ],
};
