<?php

namespace App\Modules\Tenancy\Enums;

use Carbon\CarbonInterface;

enum LeaseStatus: string
{
    case Upcoming = 'upcoming';
    case Active = 'active';
    case Ended = 'ended';

    public function label(): string
    {
        return match ($this) {
            self::Upcoming => 'Upcoming',
            self::Active => 'Active',
            self::Ended => 'Ended',
        };
    }

    public static function forDates(CarbonInterface $startsOn, CarbonInterface $endsOn, CarbonInterface $today): self
    {
        if ($startsOn->toDateString() > $today->toDateString()) {
            return self::Upcoming;
        }

        if ($endsOn->toDateString() < $today->toDateString()) {
            return self::Ended;
        }

        return self::Active;
    }
}
