<?php

namespace App\Modules\Billing\Http\Requests;

use App\Modules\Billing\Models\ChargeTemplate;
use App\Modules\Tenancy\Models\Lease;
use App\Support\Rules\MoneyAmount;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class ChargeTemplateRequest extends FormRequest
{
    /**
     * Authorize before validation: update when a template is in the route, else create on the lease.
     */
    public function authorize(): bool
    {
        $template = $this->route('chargeTemplate');

        if ($template instanceof ChargeTemplate) {
            return Gate::allows('update', $template);
        }

        $lease = $this->route('lease');

        return $lease instanceof Lease && Gate::allows('create', [ChargeTemplate::class, $lease]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'amount' => ['required', 'string', new MoneyAmount],
            'active' => ['sometimes', 'boolean'],
        ];
    }
}
