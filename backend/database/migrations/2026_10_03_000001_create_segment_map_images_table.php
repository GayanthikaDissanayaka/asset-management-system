<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('segment_map_images')) {
            return;
        }

        Schema::create('segment_map_images', function (Blueprint $table) {
            $table->bigIncrements('map_image_id');
            $table->string('file_path', 255)->unique();
            $table->string('original_name', 255);
            $table->string('mime_type', 80);
            $table->unsignedBigInteger('file_size');
            $table->string('uploaded_by', 32)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        // Uploaded map images are user data; automatic rollback must not drop them.
    }
};
