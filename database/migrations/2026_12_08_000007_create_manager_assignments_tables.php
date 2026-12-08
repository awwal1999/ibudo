<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('manager_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('manager_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('landlord_id')->constrained()->restrictOnDelete();
            $table->string('scope', 20);
            $table->jsonb('permissions')->default('[]');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index('landlord_id');
            $table->index('manager_user_id');
        });

        DB::statement('CREATE UNIQUE INDEX manager_assignments_one_active ON manager_assignments (manager_user_id, landlord_id) WHERE revoked_at IS NULL');
        DB::statement("ALTER TABLE manager_assignments ADD CONSTRAINT manager_assignments_scope_check CHECK (scope IN ('all', 'selected'))");

        Schema::create('manager_assignment_property', function (Blueprint $table) {
            $table->foreignId('manager_assignment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('property_id')->constrained()->cascadeOnDelete();

            $table->primary(['manager_assignment_id', 'property_id']);
            $table->index('property_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('manager_assignment_property');
        Schema::dropIfExists('manager_assignments');
    }
};
