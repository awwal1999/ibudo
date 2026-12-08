import { Form, Head } from '@inertiajs/react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import ManagerAccessFields from '@/components/manager-access-fields';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { index, store } from '@/routes/managers';
import type { ManagerFormOptions } from '@/types';

export default function ManagersCreate(options: ManagerFormOptions) {
    return (
        <>
            <Head title="Invite manager" />
            <div className="max-w-xl space-y-6 p-4">
                <Heading
                    title="Invite manager"
                    description="We will text them a link. The link works for 7 days."
                />
                <Form {...store.form()} className="space-y-6">
                    {({ processing, errors }) => (
                        <>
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
                            <ManagerAccessFields
                                {...options}
                                defaults={{
                                    scope: 'selected',
                                    property_ids: [],
                                    permissions: ['tenants.view'],
                                }}
                                errors={errors}
                            />
                            <Button disabled={processing}>Send invite</Button>
                        </>
                    )}
                </Form>
            </div>
        </>
    );
}

ManagersCreate.layout = {
    breadcrumbs: [{ title: 'Managers', href: index() }],
};
