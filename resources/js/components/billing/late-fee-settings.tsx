import { Form } from '@inertiajs/react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import LateFeeFields from '@/components/late-fee-fields';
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
import { describeLateFee } from '@/lib/billing';
import { update } from '@/routes/leases/late-fee';
import type { LateFeeSettings as Settings, Option } from '@/types';

type Props = {
    leaseId: number;
    lateFee: Settings;
    types: Option[];
    canManage: boolean;
};

export default function LateFeeSettings({
    leaseId,
    lateFee,
    types,
    canManage,
}: Props) {
    const [open, setOpen] = useState(false);

    return (
        <section className="space-y-2">
            <div className="flex items-center justify-between gap-2">
                <h2 className="text-lg font-semibold">Late fee</h2>
                {canManage && (
                    <Dialog open={open} onOpenChange={setOpen}>
                        <DialogTrigger asChild>
                            <Button type="button" variant="outline" size="sm">
                                Change
                            </Button>
                        </DialogTrigger>
                        <DialogContent>
                            <DialogTitle>Late fee</DialogTitle>
                            <DialogDescription>
                                Applies from the next nightly check. Fees
                                already on invoices do not change.
                            </DialogDescription>
                            <Form
                                {...update.form(leaseId)}
                                options={{ preserveScroll: true }}
                                onSuccess={() => setOpen(false)}
                                className="space-y-4"
                            >
                                {({ processing, errors }) => (
                                    <>
                                        <LateFeeFields
                                            types={types}
                                            current={lateFee}
                                            errors={errors}
                                            idPrefix="late-fee"
                                        />
                                        <InputError message={errors.lease} />
                                        <DialogFooter className="gap-2">
                                            <DialogClose asChild>
                                                <Button
                                                    type="button"
                                                    variant="secondary"
                                                >
                                                    Cancel
                                                </Button>
                                            </DialogClose>
                                            <Button disabled={processing}>
                                                Save
                                            </Button>
                                        </DialogFooter>
                                    </>
                                )}
                            </Form>
                        </DialogContent>
                    </Dialog>
                )}
            </div>
            <p
                className="text-sm text-muted-foreground"
                data-test="late-fee-description"
            >
                {describeLateFee(lateFee)}
            </p>
        </section>
    );
}
