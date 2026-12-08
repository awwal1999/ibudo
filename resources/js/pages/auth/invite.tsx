import { Form, Head, Link } from '@inertiajs/react';
import InputError from '@/components/input-error';
import TextLink from '@/components/text-link';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { dashboard, home, login } from '@/routes';
import { accept, logout, register } from '@/routes/invites';
import { notice } from '@/routes/phone/verification';

type Viewer =
    | 'guest_new'
    | 'guest_existing'
    | 'unverified'
    | 'mismatch'
    | 'ready';

type Props = {
    state: 'open' | 'accepted' | 'unavailable' | 'invalid';
    message: string | null;
    viewer: Viewer | null;
    token: string;
    invite: {
        inviter_name: string;
        description: string;
        role_label: string;
        expires_on: string;
    } | null;
};

export default function Invite({
    state,
    message,
    viewer,
    token,
    invite,
}: Props) {
    return (
        <>
            <Head title="Invitation" />
            <div className="space-y-6 text-center">
                {invite && (
                    <p className="text-sm">
                        <span className="font-medium">
                            {invite.inviter_name}
                        </span>{' '}
                        invited you to {invite.description}.
                    </p>
                )}

                {state !== 'open' ? (
                    <div className="space-y-4">
                        {message && (
                            <p className="text-sm text-muted-foreground">
                                {message}
                            </p>
                        )}
                        <Button asChild className="w-full">
                            <Link
                                href={
                                    state === 'accepted' ? dashboard() : home()
                                }
                            >
                                {state === 'accepted'
                                    ? 'Go to dashboard'
                                    : 'Go to Ibudo'}
                            </Link>
                        </Button>
                    </div>
                ) : (
                    <div className="space-y-4">
                        {invite && (
                            <p className="text-xs text-muted-foreground">
                                Role: {invite.role_label} · Expires{' '}
                                {invite.expires_on}
                            </p>
                        )}

                        {viewer === 'guest_new' && (
                            <>
                                <Button asChild className="w-full">
                                    <Link href={register(token)}>
                                        Create your account
                                    </Link>
                                </Button>
                                <p className="text-sm text-muted-foreground">
                                    Already have an account?{' '}
                                    <TextLink href={login()}>Log in</TextLink>
                                </p>
                            </>
                        )}

                        {viewer === 'guest_existing' && (
                            <Button asChild className="w-full">
                                <Link href={login()}>Log in to accept</Link>
                            </Button>
                        )}

                        {viewer === 'unverified' && (
                            <Button asChild className="w-full">
                                <Link href={notice()}>
                                    Verify your phone number
                                </Link>
                            </Button>
                        )}

                        {viewer === 'mismatch' && (
                            <>
                                <p className="text-sm text-muted-foreground">
                                    This invite was sent to a different phone
                                    number. Log out and sign in with the number
                                    that received the SMS.
                                </p>
                                <TextLink href={logout(token)} method="post">
                                    Log out
                                </TextLink>
                            </>
                        )}

                        {viewer === 'ready' && (
                            <Form {...accept.form(token)}>
                                {({ processing, errors }) => (
                                    <div className="space-y-2">
                                        <Button
                                            type="submit"
                                            className="w-full"
                                            disabled={processing}
                                            data-test="accept-invite"
                                        >
                                            {processing && <Spinner />}
                                            Accept invite
                                        </Button>
                                        <InputError message={errors.invite} />
                                    </div>
                                )}
                            </Form>
                        )}
                    </div>
                )}
            </div>
        </>
    );
}

Invite.layout = {
    title: 'You have been invited',
    description: 'Accept to get access on Ibudo',
};
