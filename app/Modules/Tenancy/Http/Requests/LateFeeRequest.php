<?php

namespace App\Modules\Tenancy\Http\Requests;

use App\Modules\Tenancy\Models\Lease;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class LateFeeRequest extends FormRequest
{
    public function authorize(): bool
    {
        $lease = $this->route('lease');

        return $lease instanceof Lease && Gate::allows('manageLateFee', $lease);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return LateFeeRules::rules(typeRequired: true);
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return LateFeeRules::messages();
    }
}
