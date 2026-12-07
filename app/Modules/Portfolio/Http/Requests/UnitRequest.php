<?php

namespace App\Modules\Portfolio\Http\Requests;

use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class UnitRequest extends FormRequest
{
    public function authorize(): bool
    {
        $unit = $this->route('unit');
        if ($unit instanceof Unit) {
            return Gate::allows('update', $unit);
        }

        $property = $this->route('property');

        return $property instanceof Property && Gate::allows('update', $property);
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
