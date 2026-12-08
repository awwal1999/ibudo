import { Form } from '@inertiajs/react';
import { useState } from 'react';
import InputError from '@/components/input-error';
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
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { store } from '@/routes/invoices';

type Props = { leaseId: number; today: string };

export default function OneOffChargeDialog({ leaseId, today }: Props) {
    const [open, setOpen] = useState(false);
    // One key per dialog opening: a double submit or retry is recognised server-side as the same write.
    const [idempotencyKey, setIdempotencyKey] = useState(() =>
        crypto.randomUUID(),
    );
    const onOpenChange = (next: boolean) => {
        if (next) {
            setIdempotencyKey(crypto.randomUUID());
        }

        setOpen(next);
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogTrigger asChild>
                <Button type="button" variant="outline" data-test="add-charge">
                    Add charge
                </Button>
            </DialogTrigger>
            <DialogContent>
                <DialogTitle>Add a one-off charge</DialogTitle>
                <DialogDescription>
                    Creates a separate invoice, for example a repair or a
                    replacement key.
                </DialogDescription>
                <Form
                    {...store.form(leaseId)}
                    options={{ preserveScroll: true }}
                    resetOnSuccess
                    onSuccess={() => setOpen(false)}
                    className="space-y-4"
                >
                    {({ processing, errors }) => (
                        <>
                            <input
                                type="hidden"
                                name="idempotency_key"
                                value={idempotencyKey}
                            />
                            <div className="grid gap-2">
                                <Label htmlFor="charge-name">What for</Label>
                                <Input
                                    id="charge-name"
                                    name="name"
                                    maxLength={100}
                                    placeholder="Broken window"
                                    required
                                />
                                <InputError message={errors.name} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="charge-amount">
                                    Amount (₦)
                                </Label>
                                <Input
                                    id="charge-amount"
                                    name="amount"
                                    inputMode="decimal"
                                    placeholder="25,000"
                                    required
                                />
                                <InputError message={errors.amount} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="charge-due-on">Due on</Label>
                                <Input
                                    id="charge-due-on"
                                    name="due_on"
                                    type="date"
                                    defaultValue={today}
                                    required
                                />
                                <InputError message={errors.due_on} />
                            </div>
                            {/* Form-level refusals: the lease was cancelled meanwhile, or this key was used on another lease. */}
                            <InputError message={errors.lease} />
                            <InputError message={errors.idempotency_key} />
                            <DialogFooter className="gap-2">
                                <DialogClose asChild>
                                    <Button type="button" variant="secondary">
                                        Cancel
                                    </Button>
                                </DialogClose>
                                <Button disabled={processing}>
                                    Add charge
                                </Button>
                            </DialogFooter>
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}
