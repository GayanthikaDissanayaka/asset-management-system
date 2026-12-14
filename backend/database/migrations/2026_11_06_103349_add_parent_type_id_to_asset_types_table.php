<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('asset_types', 'parent_type_id')) {
            Schema::table('asset_types', function (Blueprint $table) {
                $table->string('parent_type_id', 12)->nullable()->after('asset_type_id');
                $table->index('parent_type_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('asset_types', 'parent_type_id')) {
            Schema::table('asset_types', function (Blueprint $table) {
                $table->dropIndex(['parent_type_id']);
                $table->dropColumn('parent_type_id');
            });
        }
    }
};