import { Form, Head, usePage } from '@inertiajs/react';
import ConfirmAction from '@/components/confirm-action';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { destroy, index, update } from '@/routes/tenants';
import type { TenantDetail } from '@/types';

type Props = { tenant: TenantDetail; can: { delete: boolean } };

export default function TenantsEdit({ tenant, can }: Props) {
    const { errors } = usePage().props;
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
                {can.delete && (
                    <div className="space-y-2 border-t pt-6">
                        <ConfirmAction
                            form={destroy.form(tenant.id)}
                            triggerLabel="Delete tenant"
                            title="Delete tenant?"
                            description={`This permanently deletes ${tenant.name}. This cannot be undone.`}
                            confirmLabel="Delete tenant"
                            testId="delete-tenant"
                        />
                        <InputError message={errors.tenant} />
                    </div>
                )}
            </div>
        </>
    );
}

TenantsEdit.layout = {
    breadcrumbs: [{ title: 'Tenants', href: index() }],
};
