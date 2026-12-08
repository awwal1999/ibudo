<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LandlordScopeIndexesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{string, string}>
     */
    public static function indexes(): array
    {
        return [
            'properties.landlord_id' => ['properties', '(landlord_id)'],
            'units.landlord_id' => ['units', '(landlord_id)'],
            'leases (landlord_id, status)' => ['leases', '(landlord_id, status)'],
            'tenants.user_id' => ['tenants', '(user_id)'],
        ];
    }

    #[DataProvider('indexes')]
    public function test_index_exists(string $table, string $columns): void
    {
        $defs = collect(DB::select('select indexdef from pg_indexes where tablename = ?', [$table]))
            ->pluck('indexdef');

        $this->assertTrue(
            $defs->contains(fn (string $def) => str_ends_with($def, $columns)),
            "Missing index {$columns} on {$table}",
        );
    }
}
