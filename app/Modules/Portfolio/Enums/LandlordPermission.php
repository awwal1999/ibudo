<?php

namespace App\Modules\Portfolio\Enums;

enum LandlordPermission: string
{
    case TenantsView = 'tenants.view';
    case TenantsCreate = 'tenants.create';
    case TenantsEdit = 'tenants.edit';
    case LeasesManage = 'leases.manage';
    case ChargesManage = 'charges.manage';
    case PaymentsView = 'payments.view';
    case PaymentsRecordOffline = 'payments.record_offline';
    case ReportsView = 'reports.view';
    case PropertiesManage = 'properties.manage';

    public function label(): string
    {
        return match ($this) {
            self::TenantsView => 'View tenants',
            self::TenantsCreate => 'Add tenants',
            self::TenantsEdit => 'Edit tenants and invite them to Ibudo',
            self::LeasesManage => 'Create and end leases',
            self::ChargesManage => 'Manage charges',
            self::PaymentsView => 'View payments',
            self::PaymentsRecordOffline => 'Record offline payments',
            self::ReportsView => 'View reports',
            self::PropertiesManage => 'Edit properties and units',
        };
    }

    /**
     * Permissions an owner can grant to a manager today. reports.view arrives with a later phase.
     *
     * @return list<self>
     */
    public static function assignable(): array
    {
        return [
            self::PropertiesManage,
            self::TenantsView,
            self::TenantsCreate,
            self::TenantsEdit,
            self::LeasesManage,
            self::ChargesManage,
            self::PaymentsView,
            self::PaymentsRecordOffline,
        ];
    }

    /**
     * Powers that show tenant details, so granting them requires tenants.view.
     */
    public function needsTenantsView(): bool
    {
        return in_array($this, [
            self::TenantsCreate,
            self::TenantsEdit,
            self::LeasesManage,
            self::ChargesManage,
            self::PaymentsView,
            self::PaymentsRecordOffline,
        ], true);
    }

    /**
     * Keep only assignable permissions from raw stored or submitted values, in their given order.
     *
     * @param  array<mixed>  $values
     * @return list<self>
     */
    public static function filterAssignable(array $values): array
    {
        $assignable = self::assignable();

        return array_values(array_filter(
            array_map(fn (mixed $value) => is_string($value) ? self::tryFrom($value) : null, $values),
            fn (?self $permission) => $permission !== null && in_array($permission, $assignable, true),
        ));
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $permission) => ['value' => $permission->value, 'label' => $permission->label()], self::assignable());
    }
}
