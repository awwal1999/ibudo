<?php

use App\Modules\Identity\IdentityServiceProvider;
use App\Modules\Portfolio\PortfolioServiceProvider;
use App\Modules\Tenancy\TenancyServiceProvider;
use App\Providers\AppServiceProvider;
use App\Providers\FortifyServiceProvider;

return [
    AppServiceProvider::class,
    FortifyServiceProvider::class,
    IdentityServiceProvider::class,
    PortfolioServiceProvider::class,
    TenancyServiceProvider::class,
];
