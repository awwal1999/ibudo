<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leases', function (Blueprint $table) {
            // Off by default: no platform default amount until Margaret decides one.
            $table->string('late_fee_type', 10)->default('none');
            // Kobo for flat, basis points for percent, null for none.
            $table->bigInteger('late_fee_value')->nullable();
            $table->smallInteger('late_fee_grace_days')->default(0);
            $table->boolean('late_fee_recurring')->default(false);
        });

        DB::statement("ALTER TABLE leases ADD CONSTRAINT leases_late_fee_type_check CHECK (late_fee_type IN ('none', 'flat', 'percent'))");
        DB::statement("ALTER TABLE leases ADD CONSTRAINT leases_late_fee_value_check CHECK ((late_fee_type = 'none') = (late_fee_value IS NULL) AND (late_fee_value IS NULL OR late_fee_value > 0) AND (late_fee_type <> 'percent' OR late_fee_value <= 10000))");
        DB::statement('ALTER TABLE leases ADD CONSTRAINT leases_late_fee_grace_days_check CHECK (late_fee_grace_days BETWEEN 0 AND 60)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE leases DROP CONSTRAINT IF EXISTS leases_late_fee_grace_days_check');
        DB::statement('ALTER TABLE leases DROP CONSTRAINT IF EXISTS leases_late_fee_value_check');
        DB::statement('ALTER TABLE leases DROP CONSTRAINT IF EXISTS leases_late_fee_type_check');

        Schema::table('leases', function (Blueprint $table) {
            $table->dropColumn(['late_fee_type', 'late_fee_value', 'late_fee_grace_days', 'late_fee_recurring']);
        });
    }
};
