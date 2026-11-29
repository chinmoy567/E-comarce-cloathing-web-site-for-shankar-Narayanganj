<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 02: identity, Bangladesh address model, permission catalogue, grants and
 * the append-only audit log. Mirrors the final legacy schema
 * (backend/migrations/0002 + users.email_verified_at from 0025), mapped to MySQL
 * per spec 23 §4. The geography id columns on customers come with the geo
 * tables in the next migration set (Step 3).
 *
 * Value sets are varchar + CHECK (no native ENUM), mirrored by the PHP enums in
 * app/Enums; tests/shared/EnumParityTest fails if the two drift apart. The CHECK
 * lists are written out here on purpose: a migration must not change when an
 * enum changes later. Each value-set CHECK compares with COLLATE
 * utf8mb4_bin: the columns use the case-insensitive utf8mb4_unicode_ci, which
 * would otherwise let 'admin' pass as 'ADMIN' (a PostgreSQL enum is case-sensitive).
 */
return new class extends Migration
{
    public function up(): void
    {
        // Created before users: users.customer_id references it.
        Schema::create('customers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('account_type', 32)->default('GUEST');
            $table->string('full_name', 255);
            $table->string('phone_number', 20);
            $table->string('email', 255)->nullable();
            $table->string('division', 100);
            $table->string('district', 100);
            $table->string('area_unit_type', 32);
            $table->string('area_unit_name', 150);
            $table->string('ward_unit_type', 32);
            $table->string('ward_unit_name', 150);
            $table->text('detailed_address');
            $table->string('postal_code', 20)->nullable();
            $table->dateTime('created_at', 6)->useCurrent();
            $table->dateTime('updated_at', 6)->useCurrent()->useCurrentOnUpdate();

            // One row per phone: record reuse (§2.9.4), risk cache (§7.6) and
            // per-customer coupon limits (§8.8) all key off this.
            $table->unique('phone_number', 'customers_phone_number_key');
            $table->index('account_type', 'customers_account_type_idx');
        });

        DB::statement("ALTER TABLE customers
            ADD CONSTRAINT customers_account_type_check CHECK (account_type COLLATE utf8mb4_bin IN ('GUEST','REGISTERED')),
            ADD CONSTRAINT customers_area_unit_type_check CHECK (area_unit_type COLLATE utf8mb4_bin IN ('UPAZILA','THANA')),
            ADD CONSTRAINT customers_ward_unit_type_check CHECK (ward_unit_type COLLATE utf8mb4_bin IN ('UNION','WARD')),
            ADD CONSTRAINT customers_phone_number_format CHECK (phone_number REGEXP '^01[3-9][0-9]{8}$')");

        Schema::create('users', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('role', 32);
            $table->string('user_identifier', 64)->nullable();
            $table->string('phone_number', 20)->nullable();
            $table->string('email', 255)->nullable();
            $table->dateTime('email_verified_at', 6)->nullable();
            $table->string('password_hash', 255);
            $table->uuid('customer_id')->nullable();
            $table->boolean('is_system_admin')->default(false);
            // NULL for every row except the system Admin, so only that one row
            // competes for the unique key (replaces UNIQUE ((true)) WHERE is_system_admin).
            $table->tinyInteger('system_admin_flag')->nullable()->storedAs('IF(is_system_admin, 1, NULL)');
            $table->boolean('is_active')->default(true);
            $table->boolean('must_change_password')->default(false);
            $table->dateTime('last_login_at', 6)->nullable();
            $table->uuid('created_by')->nullable();
            $table->dateTime('created_at', 6)->useCurrent();
            $table->dateTime('updated_at', 6)->useCurrent()->useCurrentOnUpdate();

            // MySQL allows many NULLs in a unique index, so no partial index is needed.
            $table->unique('user_identifier', 'users_user_identifier_key');
            $table->unique('phone_number', 'users_phone_number_key');
            $table->unique('customer_id', 'users_customer_id_key');
            $table->unique('system_admin_flag', 'users_single_system_admin_key');
            $table->index('role', 'users_role_idx');

            // RESTRICT (not CASCADE) keeps customer_id usable inside the CHECK below.
            $table->foreign('customer_id', 'users_customer_id_fkey')
                ->references('id')->on('customers')->restrictOnDelete();
            $table->foreign('created_by', 'users_created_by_fkey')
                ->references('id')->on('users');
        });

        DB::statement("ALTER TABLE users
            ADD CONSTRAINT users_role_check CHECK (role COLLATE utf8mb4_bin IN ('ADMIN','MANAGER','CUSTOMER')),
            ADD CONSTRAINT users_role_shape CHECK (
                (role COLLATE utf8mb4_bin IN ('ADMIN','MANAGER') AND user_identifier IS NOT NULL AND customer_id IS NULL)
                OR (role COLLATE utf8mb4_bin = 'CUSTOMER' AND phone_number IS NOT NULL AND customer_id IS NOT NULL)
            ),
            ADD CONSTRAINT users_system_admin_is_admin CHECK (NOT is_system_admin OR role COLLATE utf8mb4_bin = 'ADMIN')");

        Schema::create('permissions', function (Blueprint $table) {
            $table->string('key', 64)->primary();
            $table->string('label', 150);
            $table->string('admin_tier', 16);
            $table->string('manager_tier', 16);
            $table->boolean('is_administrative');
        });

        DB::statement("ALTER TABLE permissions
            ADD CONSTRAINT permissions_admin_tier_check CHECK (admin_tier COLLATE utf8mb4_bin IN ('YES','ASSIGNED','NO')),
            ADD CONSTRAINT permissions_manager_tier_check CHECK (manager_tier COLLATE utf8mb4_bin IN ('YES','ASSIGNED','NO'))");

        Schema::create('user_permissions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->string('permission_key', 64);
            $table->uuid('granted_by');
            $table->dateTime('granted_at', 6)->useCurrent();

            // A repeated grant is a no-op, not a second row.
            $table->unique(['user_id', 'permission_key'], 'user_permissions_user_id_permission_key_key');

            $table->foreign('user_id', 'user_permissions_user_id_fkey')
                ->references('id')->on('users')->cascadeOnDelete();
            // A catalogue key cannot be removed while any account holds it.
            $table->foreign('permission_key', 'user_permissions_permission_key_fkey')
                ->references('key')->on('permissions')->restrictOnDelete();
            $table->foreign('granted_by', 'user_permissions_granted_by_fkey')
                ->references('id')->on('users');
        });

        // Append-only: no updated_at, and the AuditLog model refuses updates/deletes.
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('entity_type', 64);
            $table->uuid('entity_id')->nullable();
            $table->string('action', 64);
            $table->json('previous_value')->nullable();
            $table->json('new_value')->nullable();
            $table->text('reason')->nullable();
            // NULL actor = system / courier-sync actor (actor_type SYSTEM).
            $table->uuid('actor_user_id')->nullable();
            $table->string('actor_type', 16);
            $table->string('request_id', 64)->nullable();
            $table->dateTime('created_at', 6)->useCurrent();

            $table->foreign('actor_user_id', 'audit_logs_actor_user_id_fkey')
                ->references('id')->on('users');
        });

        DB::statement("ALTER TABLE audit_logs
            ADD CONSTRAINT audit_logs_actor_type_check CHECK (actor_type COLLATE utf8mb4_bin IN ('USER','SYSTEM'))");
        DB::statement('CREATE INDEX audit_logs_entity_idx ON audit_logs (entity_type, entity_id, created_at DESC)');
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('user_permissions');
        Schema::dropIfExists('permissions');
        Schema::dropIfExists('users');
        Schema::dropIfExists('customers');
    }
};
