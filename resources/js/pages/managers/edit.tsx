import { Form, Head } from '@inertiajs/react';
import Heading from '@/components/heading';
import ManagerAccessFields from '@/components/manager-access-fields';
import { Button } from '@/components/ui/button';
import { index, update } from '@/routes/managers';
import type { ManagerAccess, ManagerFormOptions } from '@/types';

type Props = ManagerFormOptions & {
    manager: ManagerAccess & { id: number; name: string; phone: string };
};

export default function ManagersEdit({ manager, ...options }: Props) {
    return (
        <>
            <Head title={`Edit ${manager.name}`} />
            <div className="max-w-xl space-y-6 p-4">
                <Heading
                    title={`Edit ${manager.name}`}
                    description={manager.phone}
                />
                <Form {...update.form(manager.id)} className="space-y-6">
                    {({ processing, errors }) => (
                        <>
                            <ManagerAccessFields
                                {...options}
                                defaults={manager}
                                errors={errors}
                            />
                            <Button disabled={processing}>Save changes</Button>
                        </>
                    )}
                </Form>
            </div>
        </>
    );
}

ManagersEdit.layout = {
    breadcrumbs: [{ title: 'Managers', href: index() }],
};
