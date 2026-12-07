<?php

use Database\Seeders\RolesSeeder;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        (new RolesSeeder)->run();
    }

    public function down(): void
    {
        // Roles are reference data; intentionally left in place.
    }
};
