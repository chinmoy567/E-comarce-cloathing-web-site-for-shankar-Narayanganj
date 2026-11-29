<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 06: the registry of every stored file (legacy 0021 + 0022), so a delete
 * never leaks an orphan and a private file carries its access class in the
 * database. `bucket` keeps its legacy name so imported rows map 1:1; it now
 * holds the Laravel disk name (`public` / `private`, spec 23 §5.3).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('storage_objects', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('bucket', 32);
            $table->string('object_path', 500);
            $table->string('visibility', 16);
            $table->string('mime_type', 100);
            $table->integer('byte_size');
            $table->integer('width')->nullable();
            $table->integer('height')->nullable();
            $table->char('checksum_sha256', 64);
            // NULL for a guest's payment screenshot.
            $table->uuid('uploaded_by')->nullable();
            $table->string('owner_entity_type', 32)->nullable();
            $table->uuid('owner_entity_id')->nullable();
            $table->dateTime('created_at', 6)->useCurrent();
            $table->dateTime('deleted_at', 6)->nullable();

            $table->unique(['bucket', 'object_path'], 'storage_objects_bucket_path_key');
            $table->index(['owner_entity_type', 'owner_entity_id'], 'storage_objects_owner_idx');

            $table->foreign('uploaded_by', 'storage_objects_uploaded_by_fkey')->references('id')->on('users');
        });

        DB::statement("ALTER TABLE storage_objects
            ADD CONSTRAINT storage_objects_visibility_check CHECK (visibility COLLATE utf8mb4_bin IN ('PUBLIC','PRIVATE')),
            ADD CONSTRAINT storage_objects_byte_size_positive_check CHECK (byte_size > 0)");

        Schema::table('product_images', function (Blueprint $table) {
            $table->foreign('storage_object_id', 'product_images_storage_object_id_fkey')
                ->references('id')->on('storage_objects');
        });
    }

    public function down(): void
    {
        Schema::table('product_images', function (Blueprint $table) {
            $table->dropForeign('product_images_storage_object_id_fkey');
        });
        Schema::dropIfExists('storage_objects');
    }
};
