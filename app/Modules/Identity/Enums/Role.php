<?php

namespace App\Modules\Identity\Enums;

enum Role: string
{
    case Landlord = 'landlord';
    case Manager = 'manager';
    case Tenant = 'tenant';
    case StaffSupport = 'staff_support';
    case StaffFinance = 'staff_finance';
    case StaffOps = 'staff_ops';
    case SuperAdmin = 'super_admin';

    public function isStaff(): bool
    {
        return in_array($this, [self::StaffSupport, self::StaffFinance, self::StaffOps, self::SuperAdmin], true);
    }

    public function label(): string
    {
        return match ($this) {
            self::Landlord => 'Landlord',
            self::Manager => 'Manager',
            self::Tenant => 'Tenant',
            self::StaffSupport => 'Support staff',
            self::StaffFinance => 'Finance staff',
            self::StaffOps => 'Operations staff',
            self::SuperAdmin => 'Super admin',
        };
    }

    /**
     * Roles that can be granted through an invite link.
     */
    public function isInvitable(): bool
    {
        return $this === self::Manager || $this === self::Tenant;
    }
}
