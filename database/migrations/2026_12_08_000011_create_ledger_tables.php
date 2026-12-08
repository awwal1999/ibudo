<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ledger_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('owner_type', 50);
            $table->unsignedBigInteger('owner_id');
            $table->string('kind', 30);
            $table->char('currency', 3);
            $table->timestamps();

            $table->unique(['owner_type', 'owner_id', 'kind', 'currency']);
        });

        Schema::create('journals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('landlord_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('description');
            $table->string('reference_type', 100)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->timestamp('posted_at');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['reference_type', 'reference_id']);
            $table->index(['landlord_id', 'posted_at']);
        });

        Schema::create('ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('journal_id')->constrained()->restrictOnDelete();
            $table->foreignId('ledger_account_id')->constrained()->restrictOnDelete();
            $table->string('direction', 6);
            $table->bigInteger('amount');
            $table->char('currency', 3);
            $table->timestamp('posted_at');
            $table->timestamp('created_at')->useCurrent();

            $table->index('ledger_account_id');
            $table->index('journal_id');
        });

        DB::statement('ALTER TABLE ledger_entries ADD CONSTRAINT ledger_entries_amount_positive CHECK (amount > 0)');
        DB::statement("ALTER TABLE ledger_entries ADD CONSTRAINT ledger_entries_direction_check CHECK (direction IN ('debit', 'credit'))");

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION ledger_reject_change() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'Ledger rows are append-only (% on %).', TG_OP, TG_TABLE_NAME;
            END;
            $$;
            CREATE TRIGGER journals_append_only BEFORE UPDATE OR DELETE ON journals
                FOR EACH ROW EXECUTE FUNCTION ledger_reject_change();
            CREATE TRIGGER ledger_entries_append_only BEFORE UPDATE OR DELETE ON ledger_entries
                FOR EACH ROW EXECUTE FUNCTION ledger_reject_change();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_entries');
        Schema::dropIfExists('journals');
        Schema::dropIfExists('ledger_accounts');
        DB::unprepared('DROP FUNCTION IF EXISTS ledger_reject_change()');
    }
};
