import { useState } from 'react';
import InputError from '@/components/input-error';
import type { ManagerAccess, ManagerFormOptions } from '@/types';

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
                    <InputError
                        message={
                            errors.property_ids ?? errors['property_ids.0']
                        }
                    />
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
                {permissions.map((permission) => (
                    <label
                        key={permission.value}
                        className="flex items-center gap-2 text-sm"
                    >
                        <input
                            type="checkbox"
                            name="permissions[]"
                            value={permission.value}
                            defaultChecked={defaults.permissions.includes(
                                permission.value,
                            )}
                        />
                        {permission.label}
                    </label>
                ))}
                <InputError
                    message={errors.permissions ?? errors['permissions.0']}
                />
            </fieldset>
        </>
    );
}
