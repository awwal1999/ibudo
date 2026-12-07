<?php

namespace App\Modules\Portfolio\Enums;

enum PropertyType: string
{
    case ApartmentBuilding = 'apartment_building';
    case House = 'house';
    case Commercial = 'commercial';
    case Mixed = 'mixed';

    public function label(): string
    {
        return match ($this) {
            self::ApartmentBuilding => 'Apartment building',
            self::House => 'House',
            self::Commercial => 'Commercial',
            self::Mixed => 'Mixed use',
        };
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $type) => ['value' => $type->value, 'label' => $type->label()], self::cases());
    }
}
