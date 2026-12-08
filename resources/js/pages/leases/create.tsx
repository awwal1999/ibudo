import { Form, Head } from '@inertiajs/react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { store } from '@/routes/leases';
import { index as tenantsIndex } from '@/routes/tenants';
import type { Option, SelectOption } from '@/types';

type Props = {
    units: (SelectOption & { occupied: boolean })[];
    tenants: SelectOption[];
    periods: Option[];
    selectedUnitId: number | null;
    selectedTenantId: number | null;
};

const selectClass = 'h-9 rounded-md border bg-transparent px-3 text-sm';

export default function LeasesCreate({
    units,
    tenants,
    periods,
    selectedUnitId,
    selectedTenantId,
}: Props) {
    return (
        <>
            <Head title="New lease" />
            <div className="max-w-xl space-y-6 p-4">
                <Heading
                    title="New lease"
                    description="Link a tenant to a unit for a rent period."
                />
                <Form {...store.form()} className="space-y-6">
                    {({ processing, errors }) => (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor="unit_id">Unit</Label>
                                <select
                                    id="unit_id"
                                    name="unit_id"
                                    required
                                    defaultValue={selectedUnitId ?? ''}
                                    className={selectClass}
                                >
                                    <option value="" disabled>
                                        Choose a unit
                                    </option>
                                    {units.map((unit) => (
                                        <option key={unit.id} value={unit.id}>
                                            {unit.label}
                                            {unit.occupied ? ' (occupied)' : ''}
                                        </option>
                                    ))}
                                </select>
                                <InputError message={errors.unit_id} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="tenant_id">Tenant</Label>
                                <select
                                    id="tenant_id"
                                    name="tenant_id"
                                    required
                                    defaultValue={selectedTenantId ?? ''}
                                    className={selectClass}
                                >
                                    <option value="" disabled>
                                        Choose a tenant
                                    </option>
                                    {tenants.map((tenant) => (
                                        <option
                                            key={tenant.id}
                                            value={tenant.id}
                                        >
                                            {tenant.label}
                                        </option>
                                    ))}
                                </select>
                                <InputError message={errors.tenant_id} />
                            </div>
                            <div className="grid grid-cols-2 gap-4">
                                <div className="grid gap-2">
                                    <Label htmlFor="starts_on">Starts</Label>
                                    <Input
                                        id="starts_on"
                                        name="starts_on"
                                        type="date"
                                        required
                                    />
                                    <InputError message={errors.starts_on} />
                                </div>
                                <div className="grid gap-2">
                                    <Label htmlFor="ends_on">Ends</Label>
                                    <Input
                                        id="ends_on"
                                        name="ends_on"
                                        type="date"
                                        required
                                    />
                                    <InputError message={errors.ends_on} />
                                </div>
                            </div>
                            <div className="grid grid-cols-2 gap-4">
                                <div className="grid gap-2">
                                    <Label htmlFor="rent">
                                        Rent per period (₦)
                                    </Label>
                                    <Input
                                        id="rent"
                                        name="rent"
                                        inputMode="decimal"
                                        required
                                        placeholder="1,200,000"
                                    />
                                    <InputError message={errors.rent} />
                                </div>
                                <div className="grid gap-2">
                                    <Label htmlFor="period">Paid</Label>
                                    <select
                                        id="period"
                                        name="period"
                                        required
                                        defaultValue="annual"
                                        className={selectClass}
                                    >
                                        {periods.map((period) => (
                                            <option
                                                key={period.value}
                                                value={period.value}
                                            >
                                                {period.label}
                                            </option>
                                        ))}
                                    </select>
                                    <InputError message={errors.period} />
                                </div>
                            </div>
                            <Button disabled={processing}>Create lease</Button>
                        </>
                    )}
                </Form>
            </div>
        </>
    );
}

LeasesCreate.layout = {
    breadcrumbs: [{ title: 'Tenants', href: tenantsIndex() }],
};
