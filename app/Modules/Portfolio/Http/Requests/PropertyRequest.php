<?php

namespace App\Modules\Portfolio\Http\Requests;

use App\Modules\Portfolio\Enums\PropertyType;
use App\Modules\Portfolio\Models\Property;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class PropertyRequest extends FormRequest
{
    public function authorize(): bool
    {
        $property = $this->route('property');

        return $property instanceof Property
            ? Gate::allows('update', $property)
            : Gate::allows('create', Property::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'address' => ['required', 'string', 'max:500'],
            'type' => ['required', Rule::enum(PropertyType::class)],
        ];
    }
}
