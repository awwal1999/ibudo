<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('properties', fn (Blueprint $table) => $table->index('landlord_id'));
        Schema::table('units', fn (Blueprint $table) => $table->index('landlord_id'));
        Schema::table('leases', fn (Blueprint $table) => $table->index(['landlord_id', 'status']));
        Schema::table('tenants', fn (Blueprint $table) => $table->index('user_id'));
    }

    public function down(): void
    {
        Schema::table('properties', fn (Blueprint $table) => $table->dropIndex(['landlord_id']));
        Schema::table('units', fn (Blueprint $table) => $table->dropIndex(['landlord_id']));
        Schema::table('leases', fn (Blueprint $table) => $table->dropIndex(['landlord_id', 'status']));
        Schema::table('tenants', fn (Blueprint $table) => $table->dropIndex(['user_id']));
    }
};
