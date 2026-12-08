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
import { store } from '@/routes/payments';

type Props = { leaseId: number; today: string };

export default function RecordPaymentDialog({ leaseId, today }: Props) {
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
                <Button type="button" data-test="record-payment">
                    Record payment
                </Button>
            </DialogTrigger>
            <DialogContent>
                <DialogTitle>Record a payment</DialogTitle>
                <DialogDescription>
                    Money the tenant paid you directly, by cash or transfer. It
                    pays the oldest unpaid invoice first; any extra is kept as
                    credit.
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
                                <Label htmlFor="payment-amount">
                                    Amount (₦)
                                </Label>
                                <Input
                                    id="payment-amount"
                                    name="amount"
                                    inputMode="decimal"
                                    placeholder="250,000"
                                    required
                                />
                                <InputError message={errors.amount} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="payment-paid-on">Paid on</Label>
                                <Input
                                    id="payment-paid-on"
                                    name="paid_on"
                                    type="date"
                                    defaultValue={today}
                                    max={today}
                                    required
                                />
                                <InputError message={errors.paid_on} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="payment-note">
                                    Note (optional)
                                </Label>
                                <Input
                                    id="payment-note"
                                    name="note"
                                    maxLength={500}
                                    placeholder="Transfer from GTBank"
                                />
                                <InputError message={errors.note} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="payment-proof">
                                    Proof (optional, JPG, PNG or PDF up to 5 MB)
                                </Label>
                                <Input
                                    id="payment-proof"
                                    name="proof"
                                    type="file"
                                    accept=".jpg,.jpeg,.png,.pdf"
                                />
                                <InputError message={errors.proof} />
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
                                    Save payment
                                </Button>
                            </DialogFooter>
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}
