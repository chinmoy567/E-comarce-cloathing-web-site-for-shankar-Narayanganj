<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 11 (idempotency, 03-payment-order 3.1): the same key with different content is a client error, not a retry.
 * orders.idempotency_key (unique) already stops a second order; these two hashes let a replay tell "same
 * attempt" from "same key, different request" or "different cart". Hashes only: no personal data is kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->char('request_fingerprint', 64)->nullable()->after('idempotency_key');
            $table->char('cart_fingerprint', 64)->nullable()->after('request_fingerprint');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['request_fingerprint', 'cart_fingerprint']);
        });
    }
};
