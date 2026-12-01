<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Spec 23 §5.3 import rehearsal: PostgreSQL compared orders.bkash_transaction_id exactly, MySQL's default
 * utf8mb4_unicode_ci compares it case-insensitively, so two legacy test orders ('<script>' and '<SCRIPT>') collided.
 * The column becomes utf8mb4_bin so the unique key accepts exactly the data PostgreSQL accepted and the import stays
 * mechanical. The app still saves new IDs trimmed and upper-cased (PaymentSubmissionService), so nothing new differs.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE orders MODIFY bkash_transaction_id VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE orders MODIFY bkash_transaction_id VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL');
    }
};
