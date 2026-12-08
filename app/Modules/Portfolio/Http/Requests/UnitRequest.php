<?php

namespace App\Modules\Portfolio\Http\Requests;

use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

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
        $ignoreId = $unit instanceof Unit ? $unit->id : null;

        return [
            'label' => [
                'required', 'string', 'max:60',
                function (string $attribute, mixed $value, Closure $fail) use ($propertyId, $ignoreId): void {
                    $taken = Unit::query()
                        ->where('property_id', $propertyId)
                        ->whereRaw('lower(label) = lower(?)', [(string) $value])
                        ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
                        ->exists();

                    if ($taken) {
                        $fail('This property already has a unit with that label.');
                    }
                },
            ],
        ];
    }
}
