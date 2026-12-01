<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 08: email OTPs (password reset, phone change) and email-change tokens.
 * Final legacy schema (0024 + 0025). Only hashes are stored, never a code or a
 * token. The legacy refresh_tokens table is not recreated: Laravel's database
 * sessions replace it (spec 23 §5.2 step 4).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('one_time_codes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('purpose', 32);
            $table->uuid('user_id');
            // SHA-256 of the lower-cased destination (email, or the new phone number).
            $table->char('destination_hash', 64);
            $table->string('code_hash', 255);
            $table->dateTime('expires_at', 6);
            $table->unsignedInteger('attempt_count')->default(0);
            // Set when the code is verified (single use).
            $table->dateTime('consumed_at', 6)->nullable();
            // Set when superseded by a newer code or after too many wrong attempts.
            $table->dateTime('invalidated_at', 6)->nullable();
            // Set when the reset grant issued for this code is redeemed (single use).
            $table->dateTime('grant_spent_at', 6)->nullable();
            $table->dateTime('created_at', 6)->useCurrent();
            // One live code per (purpose, user); NULL once consumed or invalidated.
            // VIRTUAL, not STORED: MySQL refuses a stored generated column whose base
            // column (user_id) has an ON DELETE CASCADE foreign key.
            $table->string('live_key', 80)->nullable()
                ->virtualAs("IF(consumed_at IS NULL AND invalidated_at IS NULL, CONCAT(purpose, ':', TRIM(user_id)), NULL)");

            $table->unique('live_key', 'one_time_codes_one_live_per_user_key');
            // The "N requests per account per window" count.
            $table->index(['user_id', 'purpose', 'created_at'], 'one_time_codes_user_created_idx');

            $table->foreign('user_id', 'one_time_codes_user_id_fkey')
                ->references('id')->on('users')->cascadeOnDelete();
        });

        DB::statement("ALTER TABLE one_time_codes
            ADD CONSTRAINT one_time_codes_purpose_check CHECK (purpose COLLATE utf8mb4_bin IN ('PASSWORD_RESET','PHONE_VERIFICATION'))");

        Schema::create('email_verification_tokens', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->string('new_email', 255);
            // SHA-256 of the raw token emailed to the customer.
            $table->char('token_hash', 64);
            $table->dateTime('expires_at', 6);
            $table->dateTime('consumed_at', 6)->nullable();
            $table->dateTime('created_at', 6)->useCurrent();

            $table->unique('token_hash', 'email_verification_tokens_token_hash_key');
            $table->index(['user_id', 'created_at'], 'email_verification_tokens_user_idx');

            $table->foreign('user_id', 'email_verification_tokens_user_id_fkey')
                ->references('id')->on('users')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('email_verification_tokens');
        Schema::dropIfExists('one_time_codes');
    }
};
