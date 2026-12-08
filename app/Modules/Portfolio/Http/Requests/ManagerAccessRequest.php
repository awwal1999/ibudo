<?php

namespace App\Modules\Portfolio\Http\Requests;

use App\Modules\Portfolio\Access\CurrentLandlord;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Portfolio\Enums\ManagerScope;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Shared scope/property/permission rules for inviting and editing managers.
 */
abstract class ManagerAccessRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    protected function accessRules(): array
    {
        $landlordId = app(CurrentLandlord::class)->get()->id;

        return [
            'scope' => ['required', Rule::enum(ManagerScope::class)],
            'property_ids' => ['exclude_unless:scope,selected', 'required', 'array', 'min:1'],
            'property_ids.*' => [
                'exclude_unless:scope,selected', 'integer', 'distinct',
                Rule::exists('properties', 'id')->where('landlord_id', $landlordId),
            ],
            'permissions' => [
                'nullable', 'array',
                function (string $attribute, mixed $value, Closure $fail): void {
                    $values = is_array($value) ? array_values(array_filter($value, 'is_string')) : [];
                    $needsView = array_intersect($values, [
                        LandlordPermission::TenantsCreate->value,
                        LandlordPermission::TenantsEdit->value,
                        LandlordPermission::LeasesManage->value,
                    ]) !== [];

                    if ($needsView && ! in_array(LandlordPermission::TenantsView->value, $values, true)) {
                        $fail('Tenant and lease actions need "View tenants".');
                    }
                },
            ],
            'permissions.*' => [
                'string', 'distinct',
                Rule::in(array_map(fn (LandlordPermission $permission) => $permission->value, LandlordPermission::assignable())),
            ],
        ];
    }

    /**
     * @return array{scope: string, property_ids: list<int>, permissions: list<string>}
     */
    public function access(): array
    {
        $scope = ManagerScope::from((string) $this->validated('scope'));
        $propertyIds = $scope === ManagerScope::Selected ? $this->validated('property_ids') : [];
        $permissions = $this->validated('permissions');

        $propertyIds = is_array($propertyIds) ? array_map('intval', $propertyIds) : [];
        sort($propertyIds);

        return [
            'scope' => $scope->value,
            'property_ids' => $propertyIds,
            'permissions' => is_array($permissions) ? array_values(array_map('strval', $permissions)) : [],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'phone.phone' => 'Enter a valid Nigerian phone number.',
            'property_ids.required' => 'Choose at least one property.',
            'property_ids.min' => 'Choose at least one property.',
            'property_ids.*.exists' => 'Choose properties from your own portfolio.',
        ];
    }
}
