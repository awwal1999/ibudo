<?php

namespace App\Modules\Tenancy\Http\Requests;

use App\Models\User;
use App\Modules\Portfolio\Access\LandlordAccess;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Tenancy\Enums\BillingStart;
use App\Modules\Tenancy\Enums\LateFeeType;
use App\Modules\Tenancy\Enums\LeasePeriod;
use App\Modules\Tenancy\Models\Lease;
use App\Support\BusinessDate;
use App\Support\Rules\MoneyAmount;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class LeaseRequest extends FormRequest
{
    /**
     * Authorize before validation so unauthorized users never reach the validator.
     */
    public function authorize(): bool
    {
        return Gate::allows('create', Lease::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = [
            'unit_id' => ['required', 'integer'],
            'tenant_id' => ['required', 'integer'],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['required', 'date_format:Y-m-d', 'after:starts_on'],
            'period' => ['required', Rule::enum(LeasePeriod::class)],
            'rent' => ['required', 'string', new MoneyAmount('Rent')],
            // Leases that already started must say whether the current period is billed (no default).
            'billing_start' => [
                Rule::requiredIf(fn () => is_string($this->input('starts_on')) && $this->input('starts_on') <= BusinessDate::today()->toDateString()),
                'nullable', Rule::enum(BillingStart::class),
                function (string $attribute, mixed $value, Closure $fail): void {
                    $startsOn = $this->input('starts_on');

                    if (is_string($startsOn) && $startsOn > BusinessDate::today()->toDateString() && $value !== BillingStart::LeaseStart->value) {
                        $fail('A lease that has not started yet is billed from its start.');
                    }
                },
            ],
        ];

        $lateFee = LateFeeRules::rules(typeRequired: false);
        // A late fee is a charge: setting one needs charges.manage on top of creating leases (decision 2).
        $lateFee['late_fee_type'][] = function (string $attribute, mixed $value, Closure $fail): void {
            if ($value !== null && $value !== LateFeeType::None->value && ! $this->canSetLateFee()) {
                $fail('You need permission to manage charges to set a late fee.');
            }
        };

        return array_merge($rules, $lateFee);
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['billing_start.required' => 'Choose which rent periods to bill.', ...LateFeeRules::messages()];
    }

    private function canSetLateFee(): bool
    {
        $user = $this->user();

        return $user instanceof User
            && app(LandlordAccess::class)->forUser($user)?->grants(LandlordPermission::ChargesManage) === true;
    }
}
