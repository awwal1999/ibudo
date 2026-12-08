<?php

namespace App\Modules\Tenancy\Http\Requests;

use App\Modules\Identity\Support\PhoneNumber;
use App\Modules\Portfolio\Access\CurrentLandlord;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class TenantRequest extends FormRequest
{
    /**
     * Authorize before validation so foreign records never reach the validator (no data oracle).
     */
    public function authorize(): bool
    {
        $tenant = $this->route('tenant');

        return $tenant instanceof Tenant
            ? Gate::allows('update', $tenant)
            : Gate::allows('create', Tenant::class);
    }

    protected function prepareForValidation(): void
    {
        $phone = $this->input('phone');
        $email = $this->input('email');

        $this->merge([
            'phone' => is_string($phone) ? (PhoneNumber::normalize($phone) ?? $phone) : $phone,
            'email' => is_string($email) && trim($email) !== '' ? Str::lower(trim($email)) : null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $tenant = $this->route('tenant');

        return [
            'name' => ['required', 'string', 'max:120'],
            'phone' => [
                'required', 'string', 'phone:NG',
                Rule::unique('tenants', 'phone')
                    ->where('landlord_id', app(CurrentLandlord::class)->get()->id)
                    ->ignore($tenant instanceof Tenant ? $tenant->id : null),
            ],
            'email' => ['nullable', 'string', 'email', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['phone.phone' => 'Enter a valid Nigerian phone number.'];
    }
}
