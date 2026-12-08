import { useState } from 'react';
import InputError from '@/components/input-error';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import type { LateFeeSettings, LateFeeType, Option } from '@/types';

type Props = {
    types: Option[];
    current?: LateFeeSettings;
    errors: Partial<Record<string, string>>;
    idPrefix: string;
};

const selectClass = 'h-9 rounded-md border bg-transparent px-3 text-sm';

/** Late-fee inputs for the new-lease form and the lease page dialog. Names match LateFeeRules. */
export default function LateFeeFields({
    types,
    current,
    errors,
    idPrefix,
}: Props) {
    const [type, setType] = useState<LateFeeType>(current?.type ?? 'none');
    const [recurring, setRecurring] = useState(current?.recurring ?? false);

    return (
        <div className="grid gap-4">
            <div className="grid gap-2">
                <Label htmlFor={`${idPrefix}-type`}>Late fee</Label>
                <select
                    id={`${idPrefix}-type`}
                    name="late_fee_type"
                    value={type}
                    onChange={(event) =>
                        setType(event.target.value as LateFeeType)
                    }
                    className={selectClass}
                >
                    {types.map((option) => (
                        <option key={option.value} value={option.value}>
                            {option.label}
                        </option>
                    ))}
                </select>
                <InputError message={errors.late_fee_type} />
            </div>
            {type === 'flat' && (
                <div className="grid gap-2">
                    <Label htmlFor={`${idPrefix}-amount`}>Amount (₦)</Label>
                    <Input
                        id={`${idPrefix}-amount`}
                        name="late_fee_amount"
                        inputMode="decimal"
                        defaultValue={current?.amount_input ?? ''}
                        placeholder="5,000"
                        required
                    />
                    <InputError message={errors.late_fee_amount} />
                </div>
            )}
            {type === 'percent' && (
                <div className="grid gap-2">
                    <Label htmlFor={`${idPrefix}-percent`}>
                        Percentage of unpaid rent and dues (%)
                    </Label>
                    <Input
                        id={`${idPrefix}-percent`}
                        name="late_fee_percent"
                        inputMode="decimal"
                        defaultValue={current?.percent ?? ''}
                        placeholder="5"
                        required
                    />
                    <InputError message={errors.late_fee_percent} />
                </div>
            )}
            {type !== 'none' && (
                <>
                    <div className="grid gap-2">
                        <Label htmlFor={`${idPrefix}-grace`}>
                            Grace days after the due date
                        </Label>
                        <Input
                            id={`${idPrefix}-grace`}
                            name="late_fee_grace_days"
                            type="number"
                            min={0}
                            max={60}
                            defaultValue={current?.grace_days ?? 0}
                        />
                        <InputError message={errors.late_fee_grace_days} />
                    </div>
                    <label className="flex items-center gap-2 text-sm">
                        <input
                            type="hidden"
                            name="late_fee_recurring"
                            value={recurring ? '1' : '0'}
                        />
                        <input
                            type="checkbox"
                            checked={recurring}
                            onChange={(event) =>
                                setRecurring(event.target.checked)
                            }
                        />
                        Add it again every rent period the invoice stays unpaid
                    </label>
                    <p className="text-sm text-muted-foreground">
                        Rent invoices only, checked every night. An invoice
                        already past its grace days gets the fee at the next
                        check, once for each rent period missed if it repeats.
                        Fees already added do not change.
                    </p>
                </>
            )}
        </div>
    );
}
