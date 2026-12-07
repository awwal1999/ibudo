<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('landlord_id')->constrained()->restrictOnDelete();
            $table->foreignId('unit_id')->constrained()->restrictOnDelete();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->bigInteger('rent_amount');
            $table->char('currency', 3);
            $table->string('period', 20);
            $table->string('status', 20);
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();

            $table->index(['unit_id', 'status']);
            $table->index('tenant_id');
        });

        DB::statement("CREATE UNIQUE INDEX leases_one_active_per_unit ON leases (unit_id) WHERE status = 'active'");
        DB::statement('ALTER TABLE leases ADD CONSTRAINT leases_dates_check CHECK (ends_on > starts_on)');
        DB::statement('ALTER TABLE leases ADD CONSTRAINT leases_rent_positive CHECK (rent_amount > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('leases');
    }
};
