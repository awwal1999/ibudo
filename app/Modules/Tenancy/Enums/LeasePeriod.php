<?php

namespace App\Modules\Tenancy\Enums;

use App\Modules\Tenancy\Exceptions\PeriodOutOfRangeException;
use Carbon\CarbonImmutable;

enum LeasePeriod: string
{
    case Annual = 'annual';
    case Biannual = 'biannual';
    case Quarterly = 'quarterly';
    case Monthly = 'monthly';

    public function label(): string
    {
        return match ($this) {
            self::Annual => 'Yearly',
            self::Biannual => 'Every 6 months',
            self::Quarterly => 'Every 3 months',
            self::Monthly => 'Monthly',
        };
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $period) => ['value' => $period->value, 'label' => $period->label()], self::cases());
    }

    /**
     * Length of one billing period in months.
     */
    public function months(): int
    {
        return match ($this) {
            self::Annual => 12,
            self::Biannual => 6,
            self::Quarterly => 3,
            self::Monthly => 1,
        };
    }

    /**
     * The start of the period containing $day (the last period start <= $day), counted from $startsOn without
     * drift. Returns $startsOn when $day is before it.
     */
    public function currentStart(CarbonImmutable $startsOn, CarbonImmutable $day): CarbonImmutable
    {
        return $this->startNear($startsOn, $day, false);
    }

    /**
     * The first period start (counted from $startsOn, never drifting) strictly after $day.
     */
    public function firstStartAfter(CarbonImmutable $startsOn, CarbonImmutable $day): CarbonImmutable
    {
        return $this->startNear($startsOn, $day, true);
    }

    private function startNear(CarbonImmutable $startsOn, CarbonImmutable $day, bool $after): CarbonImmutable
    {
        $target = $day->toDateString();
        $previous = $startsOn;

        for ($k = 0; $k < 1200; $k++) {
            $start = $startsOn->addMonthsNoOverflow($k * $this->months());

            if ($start->toDateString() > $target) {
                return $after || $k === 0 ? $start : $previous;
            }

            $previous = $start;
        }

        throw new PeriodOutOfRangeException('The lease dates are too far apart to work out its rent periods.');
    }

    /**
     * Whether $date is the start of some period of a lease starting on $startsOn.
     */
    public function isPeriodStart(CarbonImmutable $startsOn, CarbonImmutable $date): bool
    {
        $target = $date->toDateString();

        for ($k = 0; $k < 1200; $k++) {
            $start = $startsOn->addMonthsNoOverflow($k * $this->months())->toDateString();

            if ($start >= $target) {
                return $start === $target;
            }
        }

        return false;
    }
}
