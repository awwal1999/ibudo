<?php

namespace App\Modules\Tenancy\Data;

use App\Modules\Tenancy\Enums\LateFeeType;
use App\Modules\Tenancy\Models\Lease;
use App\Support\Money;
use InvalidArgumentException;

/**
 * A lease's late-fee settings (pending Margaret, decision 2). value is kobo for flat, basis points for percent
 * (525 = 5.25%), null for none. "None" always means no amount, no grace days and no repeat.
 */
final readonly class LateFeeSettings
{
    public const MAX_GRACE_DAYS = 60;

    public const MAX_PERCENT_BPS = 10_000;

    public function __construct(
        public LateFeeType $type,
        public ?int $value,
        public int $graceDays,
        public bool $recurring,
    ) {
        if ($type === LateFeeType::None) {
            if ($value !== null || $graceDays !== 0 || $recurring) {
                throw new InvalidArgumentException('No late fee means no amount, grace days or repeat.');
            }

            return;
        }

        if ($value === null || $value <= 0) {
            throw new InvalidArgumentException('A late fee needs an amount above zero.');
        }

        if ($type === LateFeeType::Percent && $value > self::MAX_PERCENT_BPS) {
            throw new InvalidArgumentException('A late fee cannot be more than 100%.');
        }

        if ($type === LateFeeType::Flat && $value > Money::MAX_INPUT_AMOUNT) {
            throw new InvalidArgumentException('The late fee is too large.');
        }

        if ($graceDays < 0 || $graceDays > self::MAX_GRACE_DAYS) {
            throw new InvalidArgumentException('Grace days must be between 0 and 60.');
        }
    }

    public static function none(): self
    {
        return new self(LateFeeType::None, null, 0, false);
    }

    public static function fromLease(Lease $lease): self
    {
        return new self($lease->late_fee_type, $lease->late_fee_value, $lease->late_fee_grace_days, $lease->late_fee_recurring);
    }

    /**
     * From validated input (LateFeeRules). A missing or "none" type means no late fee; other fields are ignored then.
     *
     * @param  array<string, mixed>  $input
     */
    public static function fromInput(array $input, string $currency): self
    {
        $type = LateFeeType::tryFrom(is_string($input['late_fee_type'] ?? null) ? $input['late_fee_type'] : '') ?? LateFeeType::None;
        $grace = is_numeric($input['late_fee_grace_days'] ?? null) ? (int) $input['late_fee_grace_days'] : 0;
        $recurring = filter_var($input['late_fee_recurring'] ?? false, FILTER_VALIDATE_BOOLEAN);

        return match ($type) {
            LateFeeType::None => self::none(),
            LateFeeType::Flat => new self($type, Money::fromDecimal((string) ($input['late_fee_amount'] ?? ''), $currency)->amount, $grace, $recurring),
            LateFeeType::Percent => new self($type, self::percentToBps((string) ($input['late_fee_percent'] ?? '')), $grace, $recurring),
        };
    }

    /**
     * "5.25" => 525. At most 3 integer digits and 2 decimals; parsed as strings, never floats.
     */
    public static function percentToBps(string $percent): int
    {
        if (preg_match('/^(\d{1,3})(?:\.(\d{1,2}))?\z/', trim($percent), $matches) !== 1) {
            throw new InvalidArgumentException("Invalid percentage [{$percent}].");
        }

        return ((int) $matches[1]) * 100 + (int) str_pad($matches[2] ?? '', 2, '0');
    }

    /**
     * 525 => "5.25", 550 => "5.5", 500 => "5".
     */
    public static function bpsToPercent(int $bps): string
    {
        $whole = intdiv($bps, 100);
        $fraction = rtrim(str_pad((string) ($bps % 100), 2, '0', STR_PAD_LEFT), '0');

        return $fraction === '' ? (string) $whole : "{$whole}.{$fraction}";
    }

    public function isOn(): bool
    {
        return $this->type !== LateFeeType::None;
    }

    public function equals(self $other): bool
    {
        return $this->toAudit() === $other->toAudit();
    }

    /**
     * @return array{late_fee_type: LateFeeType, late_fee_value: int|null, late_fee_grace_days: int, late_fee_recurring: bool}
     */
    public function toAttributes(): array
    {
        return [
            'late_fee_type' => $this->type,
            'late_fee_value' => $this->value,
            'late_fee_grace_days' => $this->graceDays,
            'late_fee_recurring' => $this->recurring,
        ];
    }

    /**
     * @return array{type: string, value: int|null, grace_days: int, recurring: bool}
     */
    public function toAudit(): array
    {
        return [
            'type' => $this->type->value,
            'value' => $this->value,
            'grace_days' => $this->graceDays,
            'recurring' => $this->recurring,
        ];
    }

    /**
     * Page props. $currency is the lease's rent currency.
     *
     * @return array{type: string, type_label: string, amount: Money|null, amount_input: string|null, percent: string|null, grace_days: int, recurring: bool}
     */
    public function toProps(string $currency): array
    {
        $flat = $this->type === LateFeeType::Flat ? Money::of((int) $this->value, $currency) : null;

        return [
            'type' => $this->type->value,
            'type_label' => $this->type->label(),
            'amount' => $flat,
            'amount_input' => $flat?->toDecimalString(),
            'percent' => $this->type === LateFeeType::Percent ? self::bpsToPercent((int) $this->value) : null,
            'grace_days' => $this->graceDays,
            'recurring' => $this->recurring,
        ];
    }
}
