import { Form, Head } from '@inertiajs/react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { destroy, index, update } from '@/routes/tenants';
import type { TenantDetail } from '@/types';

type Props = { tenant: TenantDetail };

export default function TenantsEdit({ tenant }: Props) {
    return (
        <>
            <Head title={`Edit ${tenant.name}`} />
            <div className="max-w-xl space-y-6 p-4">
                <Heading title={`Edit ${tenant.name}`} />
                <Form {...update.form(tenant.id)} className="space-y-6">
                    {({ processing, errors }) => (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor="name">Full name</Label>
                                <Input
                                    id="name"
                                    name="name"
                                    required
                                    defaultValue={tenant.name}
                                />
                                <InputError message={errors.name} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="phone">Phone number</Label>
                                <Input
                                    id="phone"
                                    name="phone"
                                    type="tel"
                                    required
                                    defaultValue={tenant.phone}
                                />
                                <InputError message={errors.phone} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="email">Email (optional)</Label>
                                <Input
                                    id="email"
                                    name="email"
                                    type="email"
                                    defaultValue={tenant.email ?? ''}
                                />
                                <InputError message={errors.email} />
                            </div>
                            <Button disabled={processing}>Save changes</Button>
                        </>
                    )}
                </Form>
                <Form {...destroy.form(tenant.id)} className="border-t pt-6">
                    {({ processing, errors }) => (
                        <div className="space-y-2">
                            <Button variant="destructive" disabled={processing}>
                                Delete tenant
                            </Button>
                            <InputError message={errors.tenant} />
                        </div>
                    )}
                </Form>
            </div>
        </>
    );
}

TenantsEdit.layout = {
    breadcrumbs: [{ title: 'Tenants', href: index() }],
};
