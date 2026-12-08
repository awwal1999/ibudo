<?php

namespace Tests\Unit\Billing;

use App\Modules\Billing\Enums\InvoiceStatus;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class InvoiceStatusTest extends TestCase
{
    /**
     * @return array<string, array{int, int, string, string, InvoiceStatus}>
     */
    public static function cases(): array
    {
        return [
            'unpaid, due today' => [0, 1000, '2027-01-15', '2027-01-15', InvoiceStatus::Open],
            'unpaid, due yesterday' => [0, 1000, '2027-01-14', '2027-01-15', InvoiceStatus::Overdue],
            'part paid, not due yet' => [400, 1000, '2027-01-20', '2027-01-15', InvoiceStatus::PartiallyPaid],
            'part paid, past due' => [400, 1000, '2027-01-01', '2027-01-15', InvoiceStatus::Overdue],
            'paid, past due' => [1000, 1000, '2027-01-01', '2027-01-15', InvoiceStatus::Paid],
            'paid early' => [1000, 1000, '2027-02-01', '2027-01-15', InvoiceStatus::Paid],
        ];
    }

    #[DataProvider('cases')]
    public function test_status_follows_the_paid_amount_and_the_due_date(int $paid, int $total, string $dueOn, string $today, InvoiceStatus $expected): void
    {
        // due_on is a UTC-midnight cast date; today is Lagos midnight, like BusinessDate::today().
        $status = InvoiceStatus::for($paid, $total, CarbonImmutable::parse($dueOn, 'UTC'), CarbonImmutable::parse($today, 'Africa/Lagos'));

        $this->assertSame($expected, $status);
    }

    public function test_unpaid_values_are_the_statuses_that_still_expect_money(): void
    {
        $this->assertSame(['open', 'partially_paid', 'overdue'], InvoiceStatus::unpaidValues());
        $this->assertTrue(InvoiceStatus::Overdue->isUnpaid());
        $this->assertTrue(InvoiceStatus::Open->isUnpaid());
        $this->assertFalse(InvoiceStatus::Paid->isUnpaid());
        $this->assertFalse(InvoiceStatus::Void->isUnpaid());
        $this->assertSame('Overdue', InvoiceStatus::Overdue->label());
    }
}
