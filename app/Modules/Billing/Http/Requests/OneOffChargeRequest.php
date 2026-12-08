<?php

namespace App\Modules\Billing\Http\Requests;

use App\Modules\Billing\Models\Invoice;
use App\Modules\Tenancy\Models\Lease;
use App\Support\Rules\MoneyAmount;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class OneOffChargeRequest extends FormRequest
{
    public function authorize(): bool
    {
        $lease = $this->route('lease');

        return $lease instanceof Lease && Gate::allows('create', [Invoice::class, $lease]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'amount' => ['required', 'string', new MoneyAmount],
            'due_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:2100-12-31'],
            'idempotency_key' => ['required', 'uuid'],
        ];
    }
}
