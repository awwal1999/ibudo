import { Form, Head, Link } from '@inertiajs/react';
import ConfirmAction from '@/components/confirm-action';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { destroy as destroyInvite, resend } from '@/routes/manager-invites';
import { create, destroy, edit, index } from '@/routes/managers';
import type { ManagerInviteRow, ManagerRow } from '@/types';

type Props = { managers: ManagerRow[]; invites: ManagerInviteRow[] };

export default function ManagersIndex({ managers, invites }: Props) {
    return (
        <>
            <Head title="Managers" />
            <div className="space-y-8 p-4">
                <div className="flex items-start justify-between gap-4">
                    <Heading
                        title="Managers"
                        description="People who help you run your properties"
                    />
                    <Button asChild>
                        <Link href={create()}>Invite manager</Link>
                    </Button>
                </div>

                <section className="space-y-2">
                    <h2 className="text-lg font-semibold">Active managers</h2>
                    {managers.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            No managers yet.
                        </p>
                    ) : (
                        <table className="w-full text-left text-sm">
                            <thead className="border-b text-muted-foreground">
                                <tr>
                                    <th className="py-2 font-medium">Name</th>
                                    <th className="py-2 font-medium">Covers</th>
                                    <th className="py-2 font-medium">Can</th>
                                    <th className="py-2 font-medium" />
                                </tr>
                            </thead>
                            <tbody>
                                {managers.map((manager) => (
                                    <tr key={manager.id} className="border-b">
                                        <td className="py-2">
                                            <div className="font-medium">
                                                {manager.name}
                                            </div>
                                            <div className="text-muted-foreground">
                                                {manager.phone}
                                            </div>
                                        </td>
                                        <td className="py-2">
                                            {manager.scope_label}
                                            {manager.property_names.length >
                                                0 && (
                                                <div className="text-muted-foreground">
                                                    {manager.property_names.join(
                                                        ', ',
                                                    )}
                                                </div>
                                            )}
                                        </td>
                                        <td className="py-2">
                                            {manager.permission_labels
                                                .length === 0
                                                ? 'View only'
                                                : manager.permission_labels.join(
                                                      ', ',
                                                  )}
                                        </td>
                                        <td className="space-x-2 py-2 text-right whitespace-nowrap">
                                            <Button
                                                variant="outline"
                                                size="sm"
                                                asChild
                                            >
                                                <Link href={edit(manager.id)}>
                                                    Edit
                                                </Link>
                                            </Button>
                                            <ConfirmAction
                                                form={destroy.form(manager.id)}
                                                triggerLabel="Remove"
                                                triggerSize="sm"
                                                title="Remove this manager?"
                                                description={`${manager.name} loses access to your properties immediately.`}
                                                confirmLabel="Remove access"
                                                testId={`remove-manager-${manager.id}`}
                                            />
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    )}
                </section>

                <section className="space-y-2">
                    <h2 className="text-lg font-semibold">Pending invites</h2>
                    {invites.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            No pending invites.
                        </p>
                    ) : (
                        <table className="w-full text-left text-sm">
                            <thead className="border-b text-muted-foreground">
                                <tr>
                                    <th className="py-2 font-medium">Phone</th>
                                    <th className="py-2 font-medium">Covers</th>
                                    <th className="py-2 font-medium">Status</th>
                                    <th className="py-2 font-medium" />
                                </tr>
                            </thead>
                            <tbody>
                                {invites.map((invite) => (
                                    <tr key={invite.id} className="border-b">
                                        <td className="py-2">{invite.phone}</td>
                                        <td className="py-2">
                                            {invite.scope_label}
                                        </td>
                                        <td className="py-2">
                                            {invite.expired ? (
                                                <Badge variant="outline">
                                                    Expired
                                                </Badge>
                                            ) : (
                                                <span className="text-muted-foreground">
                                                    {invite.sent_on
                                                        ? `Sent ${invite.sent_on}, expires ${invite.expires_on}`
                                                        : `Expires ${invite.expires_on}`}
                                                </span>
                                            )}
                                        </td>
                                        <td className="space-x-2 py-2 text-right whitespace-nowrap">
                                            <Form
                                                {...resend.form(invite.id)}
                                                className="inline"
                                            >
                                                {({ processing }) => (
                                                    <Button
                                                        variant="outline"
                                                        size="sm"
                                                        disabled={processing}
                                                    >
                                                        Resend
                                                    </Button>
                                                )}
                                            </Form>
                                            <ConfirmAction
                                                form={destroyInvite.form(
                                                    invite.id,
                                                )}
                                                triggerLabel="Cancel invite"
                                                triggerSize="sm"
                                                title="Cancel this invite?"
                                                description={`The link sent to ${invite.phone} will stop working.`}
                                                confirmLabel="Yes, cancel invite"
                                                testId={`cancel-invite-${invite.id}`}
                                            />
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    )}
                </section>
            </div>
        </>
    );
}

ManagersIndex.layout = {
    breadcrumbs: [{ title: 'Managers', href: index() }],
};
