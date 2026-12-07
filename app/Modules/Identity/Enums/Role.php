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
}
