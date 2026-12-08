<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('units', fn (Blueprint $table) => $table->dropUnique(['property_id', 'label']));

        DB::statement('CREATE UNIQUE INDEX units_property_id_lower_label_unique ON units (property_id, lower(label))');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS units_property_id_lower_label_unique');

        Schema::table('units', fn (Blueprint $table) => $table->unique(['property_id', 'label']));
    }
};
