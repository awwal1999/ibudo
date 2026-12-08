import { Form, Head } from '@inertiajs/react';
import Heading from '@/components/heading';
import { Button } from '@/components/ui/button';
import { edit, update } from '@/routes/landlord-context';
import type { LandlordSummary } from '@/types';

type Props = { landlords: LandlordSummary[] };

export default function ChooseLandlord({ landlords }: Props) {
    return (
        <>
            <Head title="Choose landlord" />
            <div className="max-w-xl space-y-6 p-4">
                <Heading
                    title="Who are you working for?"
                    description="Choose the landlord whose properties you want to manage. You can switch later from the landlord menu at the top of the sidebar."
                />
                {landlords.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        No landlord has given you access yet. Ask them to send
                        you an invite.
                    </p>
                ) : (
                    <ul className="divide-y rounded-md border">
                        {landlords.map((landlord) => (
                            <li
                                key={landlord.id}
                                className="flex items-center justify-between p-3"
                            >
                                <span className="font-medium">
                                    {landlord.display_name}
                                </span>
                                <Form {...update.form()}>
                                    {({ processing }) => (
                                        <>
                                            <input
                                                type="hidden"
                                                name="landlord_id"
                                                value={landlord.id}
                                            />
                                            <Button
                                                size="sm"
                                                disabled={processing}
                                                data-test={`choose-landlord-${landlord.id}`}
                                            >
                                                Continue
                                            </Button>
                                        </>
                                    )}
                                </Form>
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </>
    );
}

ChooseLandlord.layout = {
    breadcrumbs: [{ title: 'Choose landlord', href: edit() }],
};
