import { Head } from '@inertiajs/react';
import { dashboard } from '@/routes';

/**
 * Shown to signed-in users with no role yet (e.g. registered from an invite that was later cancelled).
 */
export default function Dashboard() {
    return (
        <>
            <Head title="Dashboard" />
            <div className="flex h-full flex-1 flex-col items-center justify-center p-4">
                <div
                    className="max-w-md space-y-2 rounded-xl border p-6 text-center"
                    data-test="roleless-empty-state"
                >
                    <h1 className="text-lg font-semibold">
                        Nothing to show yet
                    </h1>
                    <p className="text-sm text-muted-foreground">
                        Your account isn't connected to a landlord yet. Ask the
                        person who invited you to send a new invite.
                    </p>
                </div>
            </div>
        </>
    );
}

Dashboard.layout = {
    breadcrumbs: [
        {
            title: 'Dashboard',
            href: dashboard(),
        },
    ],
};
