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
}
