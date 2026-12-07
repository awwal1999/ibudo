import { Form, Head } from '@inertiajs/react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { create, index, store } from '@/routes/tenants';

export default function TenantsCreate() {
    return (
        <>
            <Head title="Add tenant" />
            <div className="max-w-xl space-y-6 p-4">
                <Heading
                    title="Add tenant"
                    description="Tenants don't need the app. You can record their payments yourself."
                />
                <Form {...store.form()} className="space-y-6">
                    {({ processing, errors }) => (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor="name">Full name</Label>
                                <Input id="name" name="name" required />
                                <InputError message={errors.name} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="phone">Phone number</Label>
                                <Input
                                    id="phone"
                                    name="phone"
                                    type="tel"
                                    required
                                    placeholder="0803 123 4567"
                                />
                                <InputError message={errors.phone} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="email">Email (optional)</Label>
                                <Input id="email" name="email" type="email" />
                                <InputError message={errors.email} />
                            </div>
                            <Button disabled={processing}>Save tenant</Button>
                        </>
                    )}
                </Form>
            </div>
        </>
    );
}

TenantsCreate.layout = {
    breadcrumbs: [
        { title: 'Tenants', href: index() },
        { title: 'Add tenant', href: create() },
    ],
};
