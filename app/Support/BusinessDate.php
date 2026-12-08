<?php

namespace App\Support;

use Carbon\CarbonImmutable;

final class BusinessDate
{
    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::now((string) config('ibudo.timezone'))->startOfDay();
    }
}
