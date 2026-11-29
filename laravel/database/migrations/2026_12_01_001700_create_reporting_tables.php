<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 20: reporting (legacy 0017). Reports read the operational tables; these
 * two tables keep heavy work out of the request path:
 *   - report_daily_sales: a daily rollup (Asia/Dhaka calendar day, by
 *     orders.created_at), recomputed, never incremented, by reports:refresh.
 *   - report_exports: the queue/state of asynchronous CSV exports. The file
 *     lives on the private disk.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('report_daily_sales', function (Blueprint $table) {
            $table->date('day')->primary();
            $table->unsignedInteger('orders_placed')->default(0);
            $table->unsignedInteger('orders_confirmed')->default(0);
            $table->unsignedInteger('orders_delivered')->default(0);
            $table->unsignedInteger('orders_cancelled')->default(0);
            $table->unsignedInteger('orders_returned')->default(0);
            $table->decimal('gross_subtotal', 14, 2)->default(0);
            $table->decimal('total_discount', 14, 2)->default(0);
            $table->decimal('total_shipping', 14, 2)->default(0);
            $table->decimal('net_revenue', 14, 2)->default(0);
            $table->unsignedInteger('bkash_orders')->default(0);
            $table->unsignedInteger('cod_orders')->default(0);
            $table->unsignedInteger('coupon_orders')->default(0);
            $table->dateTime('refreshed_at', 6)->useCurrent();
        });

        Schema::create('report_exports', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('requested_by');
            $table->string('report', 64);
            $table->date('range_from');
            $table->date('range_to');
            $table->string('status', 16)->default('PENDING');
            $table->string('storage_path', 500)->nullable();
            $table->text('error_message')->nullable();
            $table->dateTime('created_at', 6)->useCurrent();
            $table->dateTime('started_at', 6)->nullable();
            $table->dateTime('completed_at', 6)->nullable();

            // The legacy partial index WHERE status = 'PENDING', predicate column first.
            $table->index(['status', 'created_at'], 'report_exports_pending_idx');

            $table->foreign('requested_by', 'report_exports_requested_by_fkey')->references('id')->on('users');
        });

        DB::statement('CREATE INDEX report_exports_requested_by_idx ON report_exports (requested_by, created_at DESC)');
        DB::statement("ALTER TABLE report_exports
            ADD CONSTRAINT report_exports_status_check CHECK (status COLLATE utf8mb4_bin IN ('PENDING','PROCESSING','READY','FAILED')),
            ADD CONSTRAINT report_exports_report_check CHECK (report COLLATE utf8mb4_bin IN ('sales-summary','sales-trend','sales-by-product','sales-by-category','orders-summary','payments-summary','products-performance','products-stock','customers-summary','shipments-summary','coupons-summary')),
            ADD CONSTRAINT report_exports_range_check CHECK (range_from <= range_to)");

        // Supports the customer report aggregates (legacy 0017).
        Schema::table('customers', function (Blueprint $table) {
            $table->index('created_at', 'customers_created_at_idx');
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropIndex('customers_created_at_idx');
        });
        Schema::dropIfExists('report_exports');
        Schema::dropIfExists('report_daily_sales');
    }
};
