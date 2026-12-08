<?php

namespace App\Modules\Payments\Queries;

use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Models\Lease;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * Filters for the payments list and its CSV export. Invalid values are ignored rather than rejected.
 */
final readonly class PaymentFilters
{
    public function __construct(
        public ?int $propertyId,
        public ?string $from,
        public ?string $to,
        public ?PaymentStatus $status,
    ) {}

    public static function fromRequest(Request $request): self
    {
        $property = $request->query('property_id');
        $status = $request->query('status');

        return new self(
            is_string($property) && ctype_digit($property) ? (int) $property : null,
            self::date($request->query('from')),
            self::date($request->query('to')),
            is_string($status) ? PaymentStatus::tryFrom($status) : null,
        );
    }

    /**
     * @param  Builder<Payment>  $query
     * @return Builder<Payment>
     */
    public function apply(Builder $query): Builder
    {
        if ($this->propertyId !== null) {
            $query->whereIn('payments.lease_id', Lease::query()
                ->select('leases.id')
                ->whereIn('leases.unit_id', Unit::query()->select('units.id')->where('units.property_id', $this->propertyId)));
        }

        if ($this->from !== null) {
            $query->where('payments.paid_on', '>=', $this->from);
        }

        if ($this->to !== null) {
            $query->where('payments.paid_on', '<=', $this->to);
        }

        if ($this->status !== null) {
            $query->where('payments.status', $this->status->value);
        }

        return $query;
    }

    /**
     * @return array{property_id: int|null, from: string|null, to: string|null, status: string|null}
     */
    public function toArray(): array
    {
        return [
            'property_id' => $this->propertyId,
            'from' => $this->from,
            'to' => $this->to,
            'status' => $this->status?->value,
        ];
    }

    private static function date(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        // Postgres rejects years outside its date range, so keep to a sane window.
        return $parsed !== false && $parsed->format('Y-m-d') === $value && (int) $parsed->format('Y') >= 1900 ? $value : null;
    }
}
