<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 16: customer risk checks (legacy 0008 as reshaped by 0016). Append-only
 * history cached per customer; order_id is provenance only, so a customer can
 * be checked more than once for the same order.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_risk_checks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('customer_id');
            $table->uuid('order_id')->nullable();
            $table->string('phone_number', 20);
            $table->string('provider', 64);
            $table->decimal('risk_score', 6, 2)->nullable();
            $table->string('risk_level', 32);
            $table->integer('total_orders')->nullable();
            $table->integer('successful_orders')->nullable();
            $table->integer('returned_orders')->nullable();
            // A failed check may have no payload.
            $table->json('raw_result')->nullable();
            $table->dateTime('checked_at', 6)->useCurrent();
            $table->uuid('checked_by')->nullable();

            $table->index('order_id', 'customer_risk_checks_order_id_idx');

            $table->foreign('customer_id', 'customer_risk_checks_customer_id_fkey')
                ->references('id')->on('customers')->cascadeOnDelete();
            $table->foreign('order_id', 'customer_risk_checks_order_id_fkey')
                ->references('id')->on('orders')->nullOnDelete();
            $table->foreign('checked_by', 'customer_risk_checks_checked_by_fkey')->references('id')->on('users');
        });

        DB::statement('CREATE INDEX customer_risk_checks_customer_id_idx ON customer_risk_checks (customer_id, checked_at DESC)');
        DB::statement("ALTER TABLE customer_risk_checks
            ADD CONSTRAINT customer_risk_checks_risk_level_check CHECK (risk_level COLLATE utf8mb4_bin IN ('LOW','MEDIUM','HIGH','UNKNOWN','CHECK_FAILED'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_risk_checks');
    }
};
