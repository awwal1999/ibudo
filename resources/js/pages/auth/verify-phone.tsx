import { Form, Head } from '@inertiajs/react';
import InputError from '@/components/input-error';
import TextLink from '@/components/text-link';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { logout } from '@/routes';
import { send, verify } from '@/routes/phone/verification';

type Props = {
    phone: string;
    status?: string;
};

export default function VerifyPhone({ phone, status }: Props) {
    return (
        <>
            <Head title="Verify phone" />

            {status === 'code-sent' && (
                <div className="mb-4 text-center text-sm font-medium text-green-600">
                    A new code has been sent to {phone}.
                </div>
            )}

            <Form {...verify.form()} className="flex flex-col gap-6">
                {({ processing, errors }) => (
                    <div className="grid gap-6">
                        <div className="grid gap-2">
                            <Label htmlFor="code">6-digit code</Label>
                            <Input
                                id="code"
                                name="code"
                                inputMode="numeric"
                                autoComplete="one-time-code"
                                maxLength={6}
                                required
                                autoFocus
                            />
                            <InputError message={errors.code} />
                        </div>
                        <Button
                            type="submit"
                            className="w-full"
                            disabled={processing}
                        >
                            {processing && <Spinner />}
                            Verify
                        </Button>
                    </div>
                )}
            </Form>

            <Form {...send.form()} className="mt-4 text-center">
                {({ processing, errors }) => (
                    <>
                        <Button
                            variant="link"
                            type="submit"
                            disabled={processing}
                        >
                            Resend code
                        </Button>
                        <InputError message={errors.code} />
                    </>
                )}
            </Form>

            <div className="text-center text-sm">
                <TextLink href={logout()} method="post">
                    Log out
                </TextLink>
            </div>
        </>
    );
}

VerifyPhone.layout = {
    title: 'Verify your phone number',
    description: 'Enter the code we sent you by SMS',
};
