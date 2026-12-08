<?php

namespace Tests\Concerns;

use App\Modules\Portfolio\Models\Landlord;

trait CreatesLandlords
{
    protected function createLandlord(): Landlord
    {
        return Landlord::factory()->create();
    }
}
