<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('landlords', function (Blueprint $table) {
            $table->id();
            $table->foreignId('owner_user_id')->unique()->constrained('users')->restrictOnDelete();
            $table->string('display_name');
            $table->char('country', 2)->default('NG');
            $table->char('currency', 3)->default('NGN');
            $table->string('kyc_status', 20)->default('unverified');
            $table->boolean('payouts_enabled')->default(false);
            $table->unsignedBigInteger('fee_plan_id')->nullable();
            $table->unsignedSmallInteger('invoice_lead_days')->default(30);
            $table->timestamps();
        });

        Schema::table('audit_logs', function (Blueprint $table) {
            $table->foreign('landlord_id')->references('id')->on('landlords')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->dropForeign(['landlord_id']);
        });

        Schema::dropIfExists('landlords');
    }
};
