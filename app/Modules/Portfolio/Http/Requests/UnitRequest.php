<?php

namespace App\Modules\Portfolio\Http\Requests;

use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UnitRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // Authorization happens in the controller via policies.
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $unit = $this->route('unit');
        $property = $this->route('property');
        $propertyId = $unit instanceof Unit ? $unit->property_id : ($property instanceof Property ? $property->id : 0);

        return [
            'label' => [
                'required', 'string', 'max:60',
                Rule::unique('units', 'label')
                    ->where('property_id', $propertyId)
                    ->ignore($unit instanceof Unit ? $unit->id : null),
            ],
        ];
    }
}
