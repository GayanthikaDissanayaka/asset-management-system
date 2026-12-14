<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('users') && Schema::hasTable('roles')) {
            return;
        }

        Schema::create('asset_categories', function (Blueprint $table) {
            $table->increments('category_id');
            $table->string('category_name', 100)->unique();
            $table->string('description', 255)->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('users') && Schema::hasTable('roles')) {
            return;
        }

        Schema::dropIfExists('asset_categories');
    }
};
