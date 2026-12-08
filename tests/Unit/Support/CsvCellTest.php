<?php

namespace Tests\Unit\Support;

use App\Modules\Payments\Support\CsvCell;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CsvCellTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function cells(): array
    {
        return [
            'equals' => ['=1+1', "'=1+1"],
            'plus' => ['+1', "'+1"],
            'minus' => ['-1', "'-1"],
            'at' => ['@SUM(A1)', "'@SUM(A1)"],
            'tab' => ["\tx", "'\tx"],
            'carriage return' => ["\rx", "'\rx"],
            'empty' => ['', ''],
            'plain' => ['Alpha Court', 'Alpha Court'],
        ];
    }

    #[DataProvider('cells')]
    public function test_text(string $input, string $expected): void
    {
        $this->assertSame($expected, CsvCell::text($input));
    }
}
