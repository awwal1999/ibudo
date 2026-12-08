import { Form } from '@inertiajs/react';
import { useState } from 'react';
import ConfirmAction from '@/components/confirm-action';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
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
import { formatMoney } from '@/lib/money';
import { destroy, store, update } from '@/routes/charge-templates';
import type { ChargeTemplateRow } from '@/types';

function EditTemplateDialog({ template }: { template: ChargeTemplateRow }) {
    const [open, setOpen] = useState(false);
    const [active, setActive] = useState(template.active);

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button type="button" variant="outline" size="sm">
                    Edit
                </Button>
            </DialogTrigger>
            <DialogContent>
                <DialogTitle>Edit {template.name}</DialogTitle>
                <DialogDescription>
                    Changes apply to rent invoices issued from now on.
                </DialogDescription>
                <Form
                    {...update.form(template.id)}
                    options={{ preserveScroll: true }}
                    onSuccess={() => setOpen(false)}
                    className="space-y-4"
                >
                    {({ processing, errors }) => (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor={`template-name-${template.id}`}>
                                    Name
                                </Label>
                                <Input
                                    id={`template-name-${template.id}`}
                                    name="name"
                                    defaultValue={template.name}
                                    maxLength={100}
                                    required
                                />
                                <InputError message={errors.name} />
                            </div>
                            <div className="grid gap-2">
                                <Label
                                    htmlFor={`template-amount-${template.id}`}
                                >
                                    Amount per period (₦)
                                </Label>
                                <Input
                                    id={`template-amount-${template.id}`}
                                    name="amount"
                                    inputMode="decimal"
                                    defaultValue={template.amount_input}
                                    required
                                />
                                <InputError message={errors.amount} />
                            </div>
                            <label className="flex items-center gap-2 text-sm">
                                <input
                                    type="hidden"
                                    name="active"
                                    value={active ? '1' : '0'}
                                />
                                <input
                                    type="checkbox"
                                    checked={active}
                                    onChange={(event) =>
                                        setActive(event.target.checked)
                                    }
                                />
                                Add to new rent invoices
                            </label>
                            <DialogFooter className="gap-2">
                                <DialogClose asChild>
                                    <Button type="button" variant="secondary">
                                        Cancel
                                    </Button>
                                </DialogClose>
                                <Button disabled={processing}>Save</Button>
                            </DialogFooter>
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}

type Props = {
    leaseId: number;
    templates: ChargeTemplateRow[];
    canManage: boolean;
};

export default function ChargeTemplates({
    leaseId,
    templates,
    canManage,
}: Props) {
    return (
        <section className="space-y-4">
            <div>
                <h2 className="text-lg font-semibold">Dues</h2>
                <p className="text-sm text-muted-foreground">
                    Added to every rent invoice issued from now on, once per
                    rent period. Invoices already issued do not change.
                </p>
            </div>
            {templates.length === 0 ? (
                <p className="text-sm text-muted-foreground">No dues.</p>
            ) : (
                <ul className="divide-y rounded-md border">
                    {templates.map((template) => (
                        <li
                            key={template.id}
                            className="flex flex-wrap items-center justify-between gap-2 p-3 text-sm"
                        >
                            <div className="flex items-center gap-2">
                                <span className="font-medium">
                                    {template.name}
                                </span>
                                <span>{formatMoney(template.amount)}</span>
                                {!template.active && (
                                    <Badge variant="outline">Paused</Badge>
                                )}
                            </div>
                            {canManage && (
                                <div className="flex gap-2">
                                    <EditTemplateDialog template={template} />
                                    <ConfirmAction
                                        form={destroy.form(template.id)}
                                        triggerLabel="Remove"
                                        triggerSize="sm"
                                        variant="outline"
                                        title={`Remove ${template.name}?`}
                                        description="New rent invoices will not include it. Invoices already issued keep it."
                                        confirmLabel="Remove"
                                        testId={`remove-template-${template.id}`}
                                    />
                                </div>
                            )}
                        </li>
                    ))}
                </ul>
            )}
            {canManage && (
                <Form
                    {...store.form(leaseId)}
                    options={{ preserveScroll: true }}
                    resetOnSuccess
                    className="flex flex-wrap items-end gap-2"
                >
                    {({ processing, errors }) => (
                        <>
                            <div className="grid gap-1">
                                <Label htmlFor="new-template-name">Name</Label>
                                <Input
                                    id="new-template-name"
                                    name="name"
                                    maxLength={100}
                                    placeholder="Service charge"
                                    required
                                />
                                <InputError message={errors.name} />
                            </div>
                            <div className="grid gap-1">
                                <Label htmlFor="new-template-amount">
                                    Amount per period (₦)
                                </Label>
                                <Input
                                    id="new-template-amount"
                                    name="amount"
                                    inputMode="decimal"
                                    placeholder="50,000"
                                    required
                                />
                                <InputError message={errors.amount} />
                            </div>
                            <Button variant="outline" disabled={processing}>
                                Add dues
                            </Button>
                        </>
                    )}
                </Form>
            )}
        </section>
    );
}
