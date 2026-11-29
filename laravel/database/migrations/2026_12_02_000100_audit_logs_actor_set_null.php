<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 03, open question 5: deleting a Manager must not be blocked by (or erase)
 * the audit rows that name them. The foreign key becomes ON DELETE SET NULL; the
 * audit row keeps the actor's User ID in new_value / previous_value, written
 * when the row is created, so history still says who did what.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->dropForeign('audit_logs_actor_user_id_fkey');
            $table->foreign('actor_user_id', 'audit_logs_actor_user_id_fkey')
                ->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->dropForeign('audit_logs_actor_user_id_fkey');
            $table->foreign('actor_user_id', 'audit_logs_actor_user_id_fkey')
                ->references('id')->on('users');
        });
    }
};
