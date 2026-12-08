import { useState } from 'react';
import InputError from '@/components/input-error';
import type { ManagerAccess, ManagerFormOptions } from '@/types';

const TENANTS_VIEW = 'tenants.view';
const NEEDS_TENANTS_VIEW = [
    'tenants.create',
    'tenants.edit',
    'leases.manage',
    'charges.manage',
    'payments.view',
    'payments.record_offline',
];

/** First error for a field or any of its array items (e.g. `permissions.2`). */
function firstError(
    errors: Record<string, string | undefined>,
    prefix: string,
): string | undefined {
    const key = Object.keys(errors).find(
        (name) =>
            (name === prefix || name.startsWith(`${prefix}.`)) && errors[name],
    );

    return key ? errors[key] : undefined;
}

type Props = ManagerFormOptions & {
    defaults: ManagerAccess;
    errors: Record<string, string | undefined>;
};

export default function ManagerAccessFields({
    properties,
    permissions,
    scopes,
    defaults,
    errors,
}: Props) {
    const [scope, setScope] = useState(defaults.scope);
    const [checked, setChecked] = useState<string[]>(defaults.permissions);
    // Mirrors the server rule: tenant, lease, charge and payment actions need View tenants.
    const viewLocked = checked.some((value) =>
        NEEDS_TENANTS_VIEW.includes(value),
    );

    const toggle = (value: string, on: boolean) => {
        setChecked((current) => {
            const next = on
                ? [...current.filter((item) => item !== value), value]
                : current.filter((item) => item !== value);

            return NEEDS_TENANTS_VIEW.includes(value) &&
                on &&
                !next.includes(TENANTS_VIEW)
                ? [...next, TENANTS_VIEW]
                : next;
        });
    };

    return (
        <>
            <fieldset className="grid gap-2">
                <legend className="mb-2 text-sm font-medium">
                    Which properties?
                </legend>
                {scopes.map((option) => (
                    <label
                        key={option.value}
                        className="flex items-center gap-2 text-sm"
                    >
                        <input
                            type="radio"
                            name="scope"
                            value={option.value}
                            checked={scope === option.value}
                            onChange={() => setScope(option.value)}
                        />
                        {option.label}
                    </label>
                ))}
                <InputError message={errors.scope} />
            </fieldset>

            {scope === 'selected' && (
                <fieldset className="grid gap-2">
                    <legend className="mb-2 text-sm font-medium">
                        Properties
                    </legend>
                    {properties.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            Add a property first.
                        </p>
                    ) : (
                        properties.map((property) => (
                            <label
                                key={property.id}
                                className="flex items-center gap-2 text-sm"
                            >
                                <input
                                    type="checkbox"
                                    name="property_ids[]"
                                    value={property.id}
                                    defaultChecked={defaults.property_ids.includes(
                                        property.id,
                                    )}
                                />
                                {property.name}
                            </label>
                        ))
                    )}
                    <InputError message={firstError(errors, 'property_ids')} />
                </fieldset>
            )}

            <fieldset className="grid gap-2">
                <legend className="mb-2 text-sm font-medium">
                    What can they do?
                </legend>
                <p className="text-sm text-muted-foreground">
                    Managers can always view the properties and units they
                    cover. Deleting records, payouts and managing managers stay
                    with you.
                </p>
                <p className="text-sm text-muted-foreground">
                    Add, edit, lease, charge and payment actions need View
                    tenants.
                </p>
                {permissions.map((permission) => {
                    const locked =
                        permission.value === TENANTS_VIEW && viewLocked;

                    return (
                        <label
                            key={permission.value}
                            className="flex items-center gap-2 text-sm"
                        >
                            <input
                                type="checkbox"
                                name={locked ? undefined : 'permissions[]'}
                                value={permission.value}
                                checked={
                                    locked || checked.includes(permission.value)
                                }
                                disabled={locked}
                                onChange={(event) =>
                                    toggle(
                                        permission.value,
                                        event.target.checked,
                                    )
                                }
                            />
                            {locked && (
                                // Disabled inputs are not submitted, so send the locked value explicitly.
                                <input
                                    type="hidden"
                                    name="permissions[]"
                                    value={permission.value}
                                />
                            )}
                            {permission.label}
                        </label>
                    );
                })}
                <InputError message={firstError(errors, 'permissions')} />
            </fieldset>
        </>
    );
}
