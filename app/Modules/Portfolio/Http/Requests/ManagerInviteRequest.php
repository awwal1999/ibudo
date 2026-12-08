<?php

namespace App\Modules\Portfolio\Http\Requests;

use App\Modules\Identity\Support\PhoneNumber;
use App\Modules\Portfolio\Models\ManagerAssignment;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class ManagerInviteRequest extends ManagerAccessRequest
{
    /**
     * Authorize before validation so non-owners never reach the validator.
     */
    public function authorize(): bool
    {
        return Gate::allows('create', ManagerAssignment::class);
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
        return [
            'phone' => ['required', 'string', 'phone:NG'],
            'email' => ['nullable', 'string', 'email', 'max:255'],
            ...$this->accessRules(),
        ];
    }
}
