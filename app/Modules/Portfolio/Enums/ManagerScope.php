<?php

namespace App\Modules\Portfolio\Enums;

enum ManagerScope: string
{
    case All = 'all';
    case Selected = 'selected';

    public function label(): string
    {
        return match ($this) {
            self::All => 'All properties',
            self::Selected => 'Selected properties',
        };
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $scope) => ['value' => $scope->value, 'label' => $scope->label()], self::cases());
    }
}
