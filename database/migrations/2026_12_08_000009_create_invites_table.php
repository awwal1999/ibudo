<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inviter_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('landlord_id')->constrained()->restrictOnDelete();
            $table->string('phone', 20);
            $table->string('email')->nullable();
            $table->string('role', 30);
            $table->string('target_type', 50)->nullable();
            $table->unsignedBigInteger('target_id')->nullable();
            $table->jsonb('payload')->default('{}');
            $table->char('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('accepted_at')->nullable();
            $table->foreignId('accepted_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index(['landlord_id', 'role']);
            $table->index(['target_type', 'target_id']);
            $table->index('phone');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invites');
    }
};
