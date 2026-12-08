<?php

namespace App\Modules\Payments\Http\Requests;

use App\Modules\Payments\Models\Payment;
use App\Modules\Tenancy\Models\Lease;
use App\Support\BusinessDate;
use App\Support\Rules\MoneyAmount;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;

class RecordPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $lease = $this->route('lease');

        return $lease instanceof Lease && Gate::allows('create', [Payment::class, $lease]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'amount' => ['required', 'string', new MoneyAmount],
            'paid_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:'.BusinessDate::today()->toDateString()],
            'note' => ['nullable', 'string', 'max:500'],
            'proof' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
            'idempotency_key' => ['required', 'uuid'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'paid_on.before_or_equal' => 'The payment date cannot be in the future.',
            'proof.mimes' => 'Upload a JPG, PNG or PDF.',
            'proof.max' => 'The proof file must be 5 MB or smaller.',
        ];
    }

    public function proof(): ?UploadedFile
    {
        $file = $this->file('proof');

        return $file instanceof UploadedFile ? $file : null;
    }

    public function note(): ?string
    {
        $note = $this->validated('note');

        return is_string($note) && trim($note) !== '' ? trim($note) : null;
    }
}
