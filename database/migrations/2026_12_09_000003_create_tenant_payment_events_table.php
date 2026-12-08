<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_payment_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('landlord_id')->constrained()->restrictOnDelete();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('lease_id')->constrained()->restrictOnDelete();
            $table->foreignId('invoice_id')->constrained()->restrictOnDelete();
            $table->foreignId('payment_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('kind', 10);
            $table->integer('days_late');
            $table->bigInteger('amount');
            $table->char('currency', 3);
            $table->date('occurred_on');
            $table->timestamp('reversed_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'occurred_on']);
            $table->index('lease_id');
            $table->index('payment_id');
        });

        DB::statement("ALTER TABLE tenant_payment_events ADD CONSTRAINT tenant_payment_events_kind_check CHECK (kind IN ('on_time', 'late', 'partial', 'overdue'))");
        DB::statement("ALTER TABLE tenant_payment_events ADD CONSTRAINT tenant_payment_events_payment_check CHECK ((kind = 'overdue') = (payment_id IS NULL))");
        DB::statement('ALTER TABLE tenant_payment_events ADD CONSTRAINT tenant_payment_events_amount_positive CHECK (amount > 0)');
        DB::statement('ALTER TABLE tenant_payment_events ADD CONSTRAINT tenant_payment_events_days_late_check CHECK (days_late >= 0)');
        // One live overdue event per invoice (pending Margaret, decision 7).
        DB::statement("CREATE UNIQUE INDEX tenant_payment_events_one_overdue_per_invoice ON tenant_payment_events (invoice_id) WHERE kind = 'overdue' AND reversed_at IS NULL");

        // Append-only: no deletes; an update may only set reversed_at once (and touch updated_at).
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION tenant_payment_events_guard() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'tenant_payment_events is append-only';
                END IF;
                IF OLD.reversed_at IS NOT NULL
                    OR (to_jsonb(NEW) - 'reversed_at' - 'updated_at') IS DISTINCT FROM (to_jsonb(OLD) - 'reversed_at' - 'updated_at') THEN
                    RAISE EXCEPTION 'tenant_payment_events rows only change by setting reversed_at once';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER tenant_payment_events_append_only BEFORE UPDATE OR DELETE ON tenant_payment_events
                FOR EACH ROW EXECUTE FUNCTION tenant_payment_events_guard();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_payment_events');
        DB::unprepared('DROP FUNCTION IF EXISTS tenant_payment_events_guard()');
    }
};
