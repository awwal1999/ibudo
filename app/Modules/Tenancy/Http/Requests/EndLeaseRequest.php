<?php

namespace App\Modules\Tenancy\Http\Requests;

use App\Modules\Tenancy\Models\Lease;
use App\Support\BusinessDate;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use LogicException;

class EndLeaseRequest extends FormRequest
{
    public function authorize(): bool
    {
        $lease = $this->route('lease');

        return $lease instanceof Lease && Gate::allows('update', $lease);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $lease = $this->routeLease();

        return [
            'terminated_on' => [
                'nullable', 'date_format:Y-m-d',
                'after_or_equal:'.$lease->starts_on->toDateString(),
                'before_or_equal:'.$lease->ends_on->toDateString(),
            ],
            'undo' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'terminated_on.after_or_equal' => 'The last day cannot be before the lease starts.',
            'terminated_on.before_or_equal' => 'The last day cannot be after the lease ends.',
        ];
    }

    /**
     * The submitted last day, today clamped into the lease term when none is sent, or null for "Undo end".
     */
    public function lastDay(): ?CarbonImmutable
    {
        if ($this->boolean('undo')) {
            return null;
        }

        $value = $this->validated('terminated_on');

        return is_string($value)
            ? CarbonImmutable::parse($value)
            : $this->routeLease()->clampToTerm(BusinessDate::today());
    }

    private function routeLease(): Lease
    {
        $lease = $this->route('lease');

        if (! $lease instanceof Lease) {
            throw new LogicException('EndLeaseRequest needs a {lease} route parameter.');
        }

        return $lease;
    }
}
