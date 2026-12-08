import { Form } from '@inertiajs/react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';

type Props = {
    form: {
        action: string;
        method: 'get' | 'post' | 'put' | 'patch' | 'delete';
    };
    triggerLabel: string;
    title: string;
    description: string;
    confirmLabel: string;
    variant?: 'default' | 'destructive' | 'outline';
    confirmVariant?: 'default' | 'destructive' | 'outline';
    triggerSize?: 'default' | 'sm';
    testId?: string;
    /** Extra form fields (e.g. a date or a reason) submitted with the confirmation. */
    children?: ReactNode;
};

export default function ConfirmAction({
    form,
    triggerLabel,
    title,
    description,
    confirmLabel,
    variant = 'destructive',
    confirmVariant = 'destructive',
    triggerSize = 'default',
    testId,
    children,
}: Props) {
    const [open, setOpen] = useState(false);

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button
                    type="button"
                    variant={variant}
                    size={triggerSize}
                    data-test={testId}
                >
                    {triggerLabel}
                </Button>
            </DialogTrigger>
            <DialogContent>
                <DialogTitle>{title}</DialogTitle>
                <DialogDescription>{description}</DialogDescription>
                <Form
                    {...form}
                    options={{ preserveScroll: true }}
                    onFinish={() => setOpen(false)}
                >
                    {({ processing }) => (
                        <>
                            {children}
                            <DialogFooter className="gap-2">
                                <DialogClose asChild>
                                    <Button type="button" variant="secondary">
                                        Cancel
                                    </Button>
                                </DialogClose>
                                <Button
                                    type="submit"
                                    variant={confirmVariant}
                                    disabled={processing}
                                    data-test={
                                        testId ? `${testId}-confirm` : undefined
                                    }
                                >
                                    {confirmLabel}
                                </Button>
                            </DialogFooter>
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}
