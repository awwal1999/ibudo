<?php

namespace App\Modules\Tenancy\Http\Requests;

use App\Modules\Tenancy\Enums\BillingStart;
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
        return [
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
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['billing_start.required' => 'Choose which rent periods to bill.'];
    }
}
