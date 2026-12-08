<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('charge_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('landlord_id')->constrained()->restrictOnDelete();
            $table->foreignId('lease_id')->constrained()->restrictOnDelete();
            $table->string('name', 100);
            $table->bigInteger('amount');
            $table->char('currency', 3);
            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->index('lease_id');
        });

        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('landlord_id')->constrained()->restrictOnDelete();
            $table->foreignId('lease_id')->constrained()->restrictOnDelete();
            $table->string('kind', 10);
            $table->date('period_start')->nullable();
            $table->date('period_end')->nullable();
            $table->date('due_on');
            $table->string('status', 20);
            $table->bigInteger('total');
            $table->bigInteger('paid_amount')->default(0);
            $table->char('currency', 3);
            $table->timestamp('issued_at');
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->uuid('idempotency_key')->nullable();
            $table->timestamps();

            $table->index(['lease_id', 'status', 'due_on']);
            $table->index(['landlord_id', 'status']);
            // One-off charges submitted by users carry a key; a repeated key is the same charge (Task 8).
            $table->unique(['landlord_id', 'idempotency_key']);
        });

        Schema::create('invoice_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained()->restrictOnDelete();
            $table->string('type', 20);
            $table->string('name', 100);
            $table->bigInteger('amount');
            $table->bigInteger('paid_amount')->default(0);
            $table->char('currency', 3);
            $table->foreignId('charge_template_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->index('invoice_id');
        });

        // One period invoice per lease period, void ones included so a voided period is never re-billed.
        DB::statement("CREATE UNIQUE INDEX invoices_one_per_lease_period ON invoices (lease_id, period_start) WHERE kind = 'period'");
        DB::statement('ALTER TABLE charge_templates ADD CONSTRAINT charge_templates_amount_positive CHECK (amount > 0)');
        DB::statement('ALTER TABLE invoices ADD CONSTRAINT invoices_total_positive CHECK (total > 0)');
        DB::statement('ALTER TABLE invoices ADD CONSTRAINT invoices_paid_within_total CHECK (paid_amount >= 0 AND paid_amount <= total)');
        DB::statement("ALTER TABLE invoices ADD CONSTRAINT invoices_period_dates CHECK ((kind = 'period') = (period_start IS NOT NULL AND period_end IS NOT NULL))");
        DB::statement('ALTER TABLE invoice_lines ADD CONSTRAINT invoice_lines_amount_positive CHECK (amount > 0)');
        DB::statement('ALTER TABLE invoice_lines ADD CONSTRAINT invoice_lines_paid_within_amount CHECK (paid_amount >= 0 AND paid_amount <= amount)');
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_lines');
        Schema::dropIfExists('invoices');
        Schema::dropIfExists('charge_templates');
    }
};
