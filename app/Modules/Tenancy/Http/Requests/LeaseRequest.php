<?php

namespace App\Modules\Tenancy\Http\Requests;

use App\Modules\Tenancy\Enums\LeasePeriod;
use App\Modules\Tenancy\Models\Lease;
use App\Support\Rules\MoneyAmount;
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
        ];
    }
}
