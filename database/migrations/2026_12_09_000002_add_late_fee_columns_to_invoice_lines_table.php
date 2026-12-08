<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoice_lines', function (Blueprint $table) {
            // Step number of a late fee on its invoice (1 = first fee). Only late_fee lines have one.
            $table->smallInteger('late_fee_seq')->nullable();
            $table->timestamp('waived_at')->nullable();
            $table->foreignId('waived_by_user_id')->nullable()->constrained('users')->nullOnDelete();
        });

        // One fee per step, waived ones included, so a waived step is never applied again.
        DB::statement("CREATE UNIQUE INDEX invoice_lines_one_late_fee_per_step ON invoice_lines (invoice_id, late_fee_seq) WHERE type = 'late_fee'");
        DB::statement("ALTER TABLE invoice_lines ADD CONSTRAINT invoice_lines_late_fee_seq_check CHECK ((type = 'late_fee') = (late_fee_seq IS NOT NULL) AND (late_fee_seq IS NULL OR late_fee_seq >= 1))");
        // Only an unpaid late fee can be waived, and it stays unpaid (allocation skips waived lines).
        DB::statement("ALTER TABLE invoice_lines ADD CONSTRAINT invoice_lines_waiver_check CHECK (waived_at IS NULL OR (type = 'late_fee' AND paid_amount = 0))");
        // The daily overdue job looks for unpaid invoices past their due date.
        DB::statement("CREATE INDEX invoices_unpaid_due_on ON invoices (due_on) WHERE status IN ('open', 'partially_paid', 'overdue')");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS invoices_unpaid_due_on');
        DB::statement('ALTER TABLE invoice_lines DROP CONSTRAINT IF EXISTS invoice_lines_waiver_check');
        DB::statement('ALTER TABLE invoice_lines DROP CONSTRAINT IF EXISTS invoice_lines_late_fee_seq_check');
        DB::statement('DROP INDEX IF EXISTS invoice_lines_one_late_fee_per_step');

        Schema::table('invoice_lines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('waived_by_user_id');
            $table->dropColumn(['late_fee_seq', 'waived_at']);
        });
    }
};
