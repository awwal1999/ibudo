<?php

namespace App\Modules\Portfolio\Http\Requests;

use App\Modules\Portfolio\Models\ManagerAssignment;
use Illuminate\Support\Facades\Gate;

class ManagerAssignmentRequest extends ManagerAccessRequest
{
    public function authorize(): bool
    {
        $assignment = $this->route('assignment');

        return $assignment instanceof ManagerAssignment && Gate::allows('update', $assignment);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->accessRules();
    }
}
