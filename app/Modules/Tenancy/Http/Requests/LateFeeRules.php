<?php

namespace App\Modules\Tenancy\Http\Requests;

use App\Modules\Tenancy\Data\LateFeeSettings;
use App\Modules\Tenancy\Enums\LateFeeType;
use App\Modules\Tenancy\Rules\LateFeePercent;
use App\Support\Rules\MoneyAmount;
use Illuminate\Validation\Rule;

/**
 * Late-fee fields shared by lease creation (optional) and the edit form (type required). Fields that do not
 * belong to the chosen type are excluded, so a stale amount never blocks a percentage.
 */
final class LateFeeRules
{
    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(bool $typeRequired): array
    {
        return [
            'late_fee_type' => [$typeRequired ? 'required' : 'nullable', Rule::enum(LateFeeType::class)],
            'late_fee_amount' => ['exclude_unless:late_fee_type,flat', 'required', 'string', new MoneyAmount('Late fee')],
            'late_fee_percent' => ['exclude_unless:late_fee_type,percent', 'required', 'string', new LateFeePercent],
            'late_fee_grace_days' => ['exclude_if:late_fee_type,none', 'nullable', 'integer', 'min:0', 'max:'.LateFeeSettings::MAX_GRACE_DAYS],
            'late_fee_recurring' => ['exclude_if:late_fee_type,none', 'sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return [
            'late_fee_amount.required' => 'Enter the late fee amount.',
            'late_fee_percent.required' => 'Enter the late fee percentage.',
            'late_fee_grace_days.min' => 'Grace days cannot be negative.',
            'late_fee_grace_days.max' => 'Grace days can be at most 60.',
        ];
    }
}
